<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Closure;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Request\RequestStage;
use Throwable;
use Wikimedia\Timestamp\TimestampFormat;
use function array_diff;
use function array_filter;
use function array_flip;
use function array_keys;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function implode;
use function in_array;
use function max;
use function min;
use function number_format;
use function str_contains;
use function wfTimestamp;

/**
 * Reads the pages and their history of a wiki from its address, and makes them on this wiki. A wiki that was
 * imported before is brought up to date, as only what is newer than the last import is read again.
 */
class RemoteImporter {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::AssignKnownUsers,
	];

	/** How many of the edits that are too big are named in the report. */
	private const int TOO_LARGE_EXAMPLES = 10;

	/** @param Closure(int): void $sleep Waits for as many milliseconds as it is given. */
	public function __construct(
		private readonly Closure $sleep,
		private readonly RemoteCredentialStore $credentialStore,
		private readonly RemoteDeletedFileImporter $deletedFileImporter,
		private readonly RemoteExtrasImporter $extrasImporter,
		private readonly RemoteFileImporter $fileImporter,
		private readonly RemoteIdMap $idMap,
		private readonly RemoteImportLogger $importLogger,
		private readonly RemoteLogReader $logReader,
		private readonly RemoteLogWriter $logWriter,
		private readonly RemoteReplayer $replayer,
		private readonly RemoteRevisionReader $reader,
		private readonly RemoteRevisionWriter $writer,
		private readonly RemoteSyncState $syncState,
		private readonly RemoteTargetPreparer $targetPreparer,
		private readonly RemoteTitleMapper $titleMapper,
		private readonly RemoteUserImporter $userImporter,
		private readonly RemoteVerifier $verifier,
		private readonly RemoteWikiCleaner $wikiCleaner,
		private readonly RemoteWikiClient $client,
		private readonly ServiceOptions $options,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * @param int $requestId
	 * @param RemoteRequest $remote
	 * @param string $target The database name of the wiki to import into, which is this one.
	 * @param string $userPrefix The prefix of the names of users that are not on this wiki.
	 * @param callable(int, int): void $onBatch Called after each batch has been written, with how many edits
	 *  are done and how many there are, and which is the time to commit. The total is 0 for a part of the import
	 *  whose size is not known.
	 * @param bool $createNamespaces Whether the namespaces that this wiki lacks are asked for.
	 * @param ?callable(): bool $shouldStop Whether the time of the job is used. It is asked after each batch of
	 *  edits and after each file, once what was done is saved.
	 * @param ?callable(RequestStage): void $onStage Called when a part of the import starts that has a stage.
	 * @param int $filesDone How many files an import that stopped had done, so that the count carries on.
	 * @param bool $pagesDone Whether the pages are done already, as the import stopped while it did the files.
	 * @param ?Authority $requester Who asked for the import, as pages that need rights are left out unless they
	 *  have them. Nothing is left out if it is null.
	 * @throws RemoteNamespacesCreated If namespaces were added, as the import then has to start again.
	 * @throws RemoteTimeLimitReached If the time is used before the import is done. It can be started again.
	 * @throws RemoteWikiException If the wiki cannot be read.
	 */
	public function import(
		int $requestId,
		RemoteRequest $remote,
		string $target,
		string $userPrefix,
		callable $onBatch,
		bool $createNamespaces,
		?callable $shouldStop,
		?callable $onStage,
		int $filesDone,
		bool $pagesDone,
		?Authority $requester
	): RemoteImportResult {
		$this->writer->setRequester( $requester );
		$credentials = $this->credentialStore->get( $requestId );
		if ( $credentials === null && $this->credentialStore->getUsername( $requestId ) !== null ) {
			throw new RemoteWikiException(
				PreflightProblemKind::LoginFailed,
				'The login of the request cannot be read, so the wiki cannot be logged in to'
			);
		}

		$info = $this->client->connect( $remote->apiUrl, $credentials );
		$fetcher = new RemoteThrottledFetcher(
			$this->client->openReader( $info->apiUrl, $credentials ),
			RemotePlatforms::find( $info->apiUrl ),
			$this->sleep
		);

		$userNames = new ExternalUserNames( $userPrefix, (bool)$this->options->get( ConfigNames::AssignKnownUsers ) );
		// A namespace that was added is only known to a wiki when it starts, so the job starts again to use it.
		if ( $createNamespaces ) {
			$created = $this->targetPreparer->createNamespaces( $target, $info->namespaces );
			if ( $created ) {
				throw new RemoteNamespacesCreated( $created );
			}
		}

		$source = $remote->apiUrl;

		// The wiki is emptied once for a request, before anything is read, so that a job that carries on keeps what
		// the one before it imported.
		if ( $remote->options->clearWiki && !$this->syncState->isCleared( $remote->requestId, $target ) ) {
			$this->wikiCleaner->clear( $target );
			$this->syncState->markCleared( $remote->requestId, $target );
		}

		$notices = [];

		// What is credited to a user that has an account here goes to the account, and the rest to the name with the
		// prefix, which is changed to an account when the import is done.
		$assignKnownUsers = (bool)$this->options->get( ConfigNames::AssignKnownUsers );
		if ( $remote->options->stubUsers ) {
			$userNames = new RemoteStubUserNames(
				$userPrefix,
				$assignKnownUsers,
				$this->userImporter->loadStubs( $source, $target )
			);
		}

		$resumedFrom = $this->syncState->get( $source, $target, RemoteSyncKind::Revisions );

		// The IDs would be taken already on a wiki that has content, so they are only kept on one without. An
		// import that carries on has made the wiki not empty itself, and keeps them as it did when it started.
		$preserveIds = $remote->options->preserveIds &&
			( $resumedFrom !== null || $this->targetPreparer->isEmpty( $target ) );

		$since = $this->getStart( $resumedFrom );

		// What was done to the pages since, such as moving or deleting them, is brought over before the edits are
		// read, as an edit of a page that was moved is written to the title that it has now.
		$replay = new RemoteReplayResult( 0, 0, 0, 0, 0 );
		if ( $resumedFrom !== null && !$pagesDone ) {
			$replayBefore = $this->syncState->get( $source, $target, RemoteSyncKind::Replay );
			$replay = $this->replayer->replay(
				$fetcher,
				$info,
				$remote,
				$target,
				$replayBefore === null ?
					(string)$since :
					(string)wfTimestamp( TimestampFormat::ISO_8601, $replayBefore ),
				$preserveIds,
				$userNames,
				function ( string $reached ) use ( $source, $target, $replayBefore ): void {
					$this->remember( $source, $target, RemoteSyncKind::Replay, $reached, $replayBefore );
				},
				$shouldStop
			);
		}

		// The edits that are here already count as done, so that the count carries on when an import starts again.
		$known = $since === null ? 0 : $this->idMap->count( $source, $target, RemoteIdType::Revision );
		$total = max( $info->revisions, $known, 1 );
		$done = $known;
		$added = 0;
		$skipped = 0;
		$latest = '';
		$unsupported = [];
		$tooLarge = [ 'count' => 0, 'examples' => [] ];

		$pageIds = $remote->options->pageIds ? array_flip( $remote->options->pageIds ) : null;

		$batches = $pagesDone ?
			[] :
			$this->reader->read( $fetcher, $info->apiUrl, $since, $remote->options->namespaces );
		foreach ( $batches as $batch ) {
			$skipped += $batch['skipped'];

			$imported = $this->idMap->getMany(
				$source,
				$target,
				RemoteIdType::Revision,
				array_map( static fn ( RemoteRevision $revision ): int => $revision->id, $batch['revisions'] )
			);

			$pages = [];
			$revisions = [];
			$titles = [];
			$counts = [];
			$this->writer->startBatch(
				$preserveIds,
				array_values( array_diff(
					array_map( static fn ( RemoteRevision $revision ): int => $revision->id, $batch['revisions'] ),
					array_keys( $imported )
				) )
			);

			try {
				foreach ( $batch['revisions'] as $revision ) {
					$latest = max( $latest, $revision->timestamp );
					if ( isset( $imported[$revision->id] ) ) {
						continue;
					}

					if ( $pageIds !== null && !isset( $pageIds[$revision->pageId] ) ) {
						continue;
					}

					if ( $this->isSkipped( $remote, $revision ) ) {
						$skipped++;
						continue;
					}

					$title = $this->titleMapper->map( $revision->namespace, $revision->title, $info->namespaces );
					if ( $title instanceof Title ) {
						$this->countUnsupported( $unsupported, $title, $revision );
					}

					if ( $title instanceof Title && $this->writer->isTooLarge( $revision ) ) {
						$this->countTooLarge( $tooLarge, $title, $revision );
						$skipped++;
						continue;
					}

					$written = $title instanceof Title ?
						$this->writer->write( $title, $revision, $preserveIds, $userNames ) :
						null;

					if ( $written === null ) {
						$skipped++;
						continue;
					}

					$pages[$revision->pageId] = $written->pageId;
					$revisions[$revision->id] = $written->revisionId;
					if ( $written->added ) {
						$added++;
					}

					if ( $written->added && $title instanceof Title ) {
						$titles[$written->pageId] = $title;
						$counts[$written->pageId] = ( $counts[$written->pageId] ?? 0 ) + 1;
					}
				}
			} catch ( Throwable $e ) {
				// The pages still get what was written to them, but if that cannot be done either, as when the
				// transaction failed, it must not hide the error that made the batch stop.
				try {
					$this->writer->finishBatch();
				} catch ( Throwable ) {
					$this->writer->abortBatch();
				}

				throw $e;
			}

			// The pages are pointed at their newest edit once, here, and not for every edit.
			$this->writer->finishBatch();

			foreach ( $titles as $pageId => $title ) {
				$this->importLogger->log( $title, $counts[$pageId], $requestId, $remote->apiUrl );
			}

			$done += count( $batch['revisions'] ) + $batch['skipped'];

			// What was reached is written with the edits and committed with them, so no row stays locked
			// while the next batch is read.
			$this->idMap->setMany( $source, $target, RemoteIdType::Page, $pages );
			$this->idMap->setMany( $source, $target, RemoteIdType::Revision, $revisions );
			$this->remember( $source, $target, RemoteSyncKind::Revisions, $latest, $resumedFrom );
			$onBatch( min( $done, $total ), $total );

			if ( $shouldStop !== null && $shouldStop() ) {
				throw new RemoteTimeLimitReached();
			}
		}

		if ( $remote->options->deleted && !$pagesDone && $onStage !== null ) {
			$onStage( RequestStage::DeletedPages );
		}

		[ $deletedAdded, $deletedSkipped ] = $remote->options->deleted && !$pagesDone ?
			$this->importDeleted(
				$fetcher,
				$info,
				$remote,
				$target,
				$preserveIds,
				$userNames,
				$onBatch,
				$unsupported,
				$tooLarge,
				$notices
			) :
			[ 0, 0 ];

		$this->addTooLargeNotice( $notices, $tooLarge );
		$this->addWithheldNotices( $notices );

		$logsAdded = 0;
		$logsSkipped = 0;
		if ( $remote->options->logs && !$pagesDone ) {
			if ( $onStage !== null ) {
				$onStage( RequestStage::Logs );
			}

			$logsBefore = $this->syncState->get( $source, $target, RemoteSyncKind::Logs );
			$logsSince = $this->getStart( $logsBefore );
			$latestLog = '';
			$logTypes = $remote->options->logTypes;
			$logType = count( $logTypes ) === 1 ? $logTypes[0] : null;
			foreach ( $this->logReader->read( $fetcher, $info->apiUrl, $logType, $logsSince ) as $batch ) {
				if ( count( $logTypes ) > 1 ) {
					$batch['entries'] = array_values( array_filter(
						$batch['entries'],
						static fn ( RemoteLogEntry $entry ): bool => in_array( $entry->type, $logTypes, true )
					) );
				}

				$logsSkipped += $batch['skipped'];

				$importedLogs = $this->idMap->getMany(
					$source,
					$target,
					RemoteIdType::Log,
					array_map( static fn ( RemoteLogEntry $entry ): int => $entry->id, $batch['entries'] )
				);

				$logs = [];
				foreach ( $batch['entries'] as $entry ) {
					$latestLog = max( $latestLog, $entry->timestamp );
					if ( isset( $importedLogs[$entry->id] ) ) {
						continue;
					}

					// A line whose page the wiki hides has no page to put it on.
					$title = $entry->title === '' ?
						null :
						$this->titleMapper->map( $entry->namespace, $entry->title, $info->namespaces );
					if ( $entry->title !== '' && !$title instanceof Title ) {
						$logsSkipped++;
						continue;
					}

					$logs[$entry->id] = $this->logWriter->write( $title, $entry, $preserveIds, $userNames );
					$logsAdded++;
				}

				$this->idMap->setMany( $source, $target, RemoteIdType::Log, $logs );
				$onBatch( $logsAdded + $logsSkipped, 0 );
			}

			$this->remember( $source, $target, RemoteSyncKind::Logs, $latestLog, $logsBefore );
			$onBatch( $logsAdded + $logsSkipped, 0 );
		}

		$hasExtras = $remote->options->protections || $remote->options->interwiki || $remote->options->abuseFilters;
		if ( $hasExtras && !$pagesDone && $onStage !== null ) {
			$onStage( RequestStage::Extras );
		}

		$extrasDone = 0;
		$extras = $pagesDone ?
			new RemoteExtrasResult( 0, 0, 0, 0, 0, 0 ) :
			$this->extrasImporter->import(
				$fetcher,
				$info,
				$remote,
				$target,
				$preserveIds,
				static function () use ( $onBatch, &$extrasDone ): void {
					$onBatch( ++$extrasDone, 0 );
				},
				$notices
			);

		// The files are last, as they take the longest, and they are done in a stage of their own.
		if ( $onStage !== null ) {
			$onStage( RequestStage::Files );
		}

		$filesAdded = 0;
		$filesSkipped = 0;
		$fileTotal = max( $info->files, $filesDone, 1 );
		if ( $info->files > 0 ) {
			$filesBefore = $this->syncState->get( $source, $target, RemoteSyncKind::Files );
			$files = $this->fileImporter->import(
				$fetcher,
				$info->apiUrl,
				$info->namespaces,
				$userNames,
				// The lines of the log of the imported wiki are used for uploads, so those that uploading makes
				// would be a second one for each.
				$remote->options->logs && ( !$remote->options->logTypes ||
					in_array( 'upload', $remote->options->logTypes, true ) ),
				$remote->options->pageIds,
				$this->getStart( $filesBefore ),
				function ( string $latestFile, int $count ) use (
					$onBatch, $shouldStop, $source, $target, $filesBefore, $filesDone, $fileTotal
				): void {
					// What was reached is saved before the time is checked, so that a new job carries on from it.
					$this->remember( $source, $target, RemoteSyncKind::Files, $latestFile, $filesBefore );
					$onBatch( min( $filesDone + $count, $fileTotal ), $fileTotal );

					if ( $shouldStop !== null && $shouldStop() ) {
						throw new RemoteTimeLimitReached( $filesDone + $count );
					}
				}
			);

			$filesAdded = $files['added'];
			$filesSkipped = $files['skipped'];
			$this->remember( $source, $target, RemoteSyncKind::Files, $files['latest'], $filesBefore );
			$onBatch( $fileTotal, $fileTotal );
		}

		// The files that were deleted come after the others, as what is wanted of a wiki is the files that it has.
		$deletedFiles = new RemoteDeletedFilesResult( 0, 0, 0 );
		if ( $remote->options->deleted ) {
			if ( $onStage !== null ) {
				$onStage( RequestStage::DeletedFiles );
			}

			$deletedFilesDone = 0;
			$imported = $this->deletedFileImporter->import(
				$fetcher,
				$info->apiUrl,
				$userNames,
				$remote->options->imagesUrl,
				static function () use ( $onBatch, $shouldStop, $fileTotal, &$deletedFilesDone ): void {
					$onBatch( ++$deletedFilesDone, 0 );

					if ( $shouldStop !== null && $shouldStop() ) {
						throw new RemoteTimeLimitReached( $fileTotal );
					}
				}
			);

			if ( $imported['denied'] !== '' ) {
				$notices[] = 'The deleted files were left out, as the wiki does not let them be read: ' .
					$imported['denied'] . '. A login that may view deleted files can import them.';
			}

			$deletedFiles = new RemoteDeletedFilesResult(
				$imported['added'],
				$imported['skipped'],
				$imported['missing']
			);
		}

		if ( $remote->options->stubUsers || $remote->options->blocks ) {
			if ( $onStage !== null ) {
				$onStage( RequestStage::Users );
			}

			$accounts = null;
			if ( $remote->options->stubUsers ) {
				$accounts = $this->userImporter->importUsers(
					$fetcher,
					$info->apiUrl,
					$source,
					$target,
					$userPrefix,
					$onBatch
				);

				$userNames = new RemoteStubUserNames(
					$userPrefix,
					$assignKnownUsers,
					$this->userImporter->loadStubs( $source, $target )
				);
			}

			$blocks = $remote->options->blocks ?
				$this->userImporter->importBlocks(
					$fetcher,
					$info->apiUrl,
					$source,
					$target,
					$info->namespaces,
					$userNames,
					$remote->options->deleted,
					$remote->options->stubUsers,
					$onBatch
				) :
				null;

			$this->addAccountNotice( $notices, $accounts, $blocks );
		}

		return new RemoteImportResult(
			$added,
			$skipped,
			$deletedAdded,
			$deletedSkipped,
			$deletedFiles,
			$filesAdded,
			$filesSkipped,
			$logsAdded,
			$logsSkipped,
			$replay,
			$extras,
			$unsupported,
			$notices,
			$this->verifier->verify(
				$fetcher,
				$info,
				$remote,
				$target,
				$preserveIds,
				$userNames,
				$shouldStop
			),
			$resumedFrom
		);
	}

	/**
	 * Puts the edits of the pages that were deleted in the archive. A page that was deleted lately can have edits
	 * that are much older, so all of them are read each time, and those that are here already are left out.
	 *
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target
	 * @param bool $preserveIds Whether the edits keep the IDs that they have on the imported wiki.
	 * @param ExternalUserNames $userNames
	 * @param callable(int, int): void $onBatch
	 * @param array<string, int> &$unsupported What cannot be kept, by name, which this adds to.
	 * @param array{count: int, examples: list<string>} &$tooLarge The edits that are too big, which this adds to.
	 * @param list<string> &$notices What was left out, which this adds to.
	 * @return array{int, int} How many edits were put in the archive, and how many could not be.
	 */
	private function importDeleted(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		bool $preserveIds,
		ExternalUserNames $userNames,
		callable $onBatch,
		array &$unsupported,
		array &$tooLarge,
		array &$notices
	): array {
		$added = 0;
		$skipped = 0;
		$pageIds = $remote->options->pageIds ? array_flip( $remote->options->pageIds ) : null;

		try {
			foreach ( $this->reader->readDeleted( $fetcher, $info->apiUrl, $remote->options->namespaces ) as $batch ) {
				$skipped += $batch['skipped'];

				$ids = array_map( static fn ( RemoteRevision $revision ): int => $revision->id, $batch['revisions'] );
				$archivedBefore = $this->idMap->getMany( $remote->apiUrl, $target, RemoteIdType::Archive, $ids );
				$live = $this->idMap->getMany( $remote->apiUrl, $target, RemoteIdType::Revision, $ids );

				$archived = [];
				foreach ( $batch['revisions'] as $revision ) {
					// An edit that was made here before its page was deleted there is already here with its page.
					if ( isset( $archivedBefore[$revision->id] ) || isset( $live[$revision->id] ) ) {
						continue;
					}

					if ( $pageIds !== null && !isset( $pageIds[$revision->pageId] ) ) {
						continue;
					}

					if ( $this->isSkipped( $remote, $revision ) ) {
						$skipped++;
						continue;
					}

					$title = $this->titleMapper->map( $revision->namespace, $revision->title, $info->namespaces );
					if ( $title instanceof Title ) {
						$this->countUnsupported( $unsupported, $title, $revision );
					}

					if ( $title instanceof Title && $this->writer->isTooLarge( $revision ) ) {
						$this->countTooLarge( $tooLarge, $title, $revision );
						$skipped++;
						continue;
					}

					$written = $title instanceof Title ?
						$this->writer->writeDeleted( $title, $revision, $preserveIds, $userNames ) :
						null;

					if ( $written === null ) {
						$skipped++;
						continue;
					}

					$archived[$revision->id] = $written->revisionId;
					if ( $written->added ) {
						$added++;
					}
				}

				$this->idMap->setMany( $remote->apiUrl, $target, RemoteIdType::Archive, $archived );
				$onBatch( $added + $skipped, 0 );
			}
		} catch ( RemoteWikiException $e ) {
			if ( $e->kind !== PreflightProblemKind::PermissionDenied ) {
				throw $e;
			}

			$notices[] = 'The deleted edits were left out, as the wiki does not let them be read: ' .
				$e->getMessage() . '. A login that may view deleted history and deleted text can import them.';
		}

		return [ $added, $skipped ];
	}

	/** @param array{count: int, examples: list<string>} &$tooLarge */
	private function countTooLarge( array &$tooLarge, Title $title, RemoteRevision $revision ): void {
		$tooLarge['count']++;
		if ( count( $tooLarge['examples'] ) < self::TOO_LARGE_EXAMPLES ) {
			$tooLarge['examples'][] = $title->getPrefixedText() . ' (edit ' . $revision->id . ')';
		}
	}

	/** @param list<string> &$notices */
	private function addWithheldNotices( array &$notices ): void {
		foreach ( $this->writer->getWithheld() as $rights => $titles ) {
			$notices[] = number_format( count( $titles ) ) . ' pages were left out, as the requester does not have ' .
				"the rights $rights here, such as " . implode( ', ', array_slice( $titles, 0, 5 ) ) . '.';
		}
	}

	/**
	 * @param list<string> &$notices
	 * @param array{count: int, examples: list<string>} $tooLarge
	 */
	private function addTooLargeNotice( array &$notices, array $tooLarge ): void {
		if ( $tooLarge['count'] === 0 ) {
			return;
		}

		$names = implode( ', ', $tooLarge['examples'] );
		$more = $tooLarge['count'] - count( $tooLarge['examples'] );
		if ( $more > 0 ) {
			$names .= ', and ' . number_format( $more ) . ' more';
		}

		$notices[] = 'Edits bigger than the ' . number_format( $this->writer->getMaxBytes() / 1024 ) .
			' KB that a page can be here were left out (' . number_format( $tooLarge['count'] ) . "): $names.";
	}

	/**
	 * @param list<string> &$notices
	 * @param ?array<string, int> $accounts How many accounts were made, converted, kept and so on, by the name of the
	 *  count.
	 * @param ?array<string, int> $blocks How many blocks were added and skipped, and accounts made for them.
	 */
	private function addAccountNotice( array &$notices, ?array $accounts, ?array $blocks ): void {
		if ( $accounts !== null ) {
			$this->addAccountCounts( $notices, $accounts );
		}

		if ( $blocks !== null ) {
			$notices[] = number_format( $blocks['added'] ) . ' blocks were copied and ' .
				number_format( $blocks['skipped'] ) . ' were left out, as they were over, hid the name of a user ' .
				'without the deleted things being imported, or were of a user that cannot have an account.';

			if ( $blocks['created'] > 0 ) {
				$notices[] = number_format( $blocks['created'] ) . ' accounts were made for users that were blocked ' .
					'and did nothing else.';
			}
		}
	}

	/**
	 * @param list<string> &$notices
	 * @param array<string, int> $accounts How many accounts were made, converted, kept and so on, by the name of the
	 *  count.
	 */
	private function addAccountCounts( array &$notices, array $accounts ): void {
		$notices[] = number_format( $accounts['created'] ) . ' accounts were made for the users, and what ' .
			number_format( $accounts['converted'] ) . ' names did was credited to them.';

		if ( $accounts['renamed'] > 0 ) {
			$notices[] = number_format( $accounts['renamed'] ) . ' accounts were renamed to the name that their user ' .
				'has on the imported wiki now.';
		}

		if ( $accounts['granted'] > 0 ) {
			$notices[] = number_format( $accounts['granted'] ) . ' groups were given to the accounts that were made.';
		}

		if ( $accounts['suffixed'] > 0 ) {
			$notices[] = number_format( $accounts['suffixed'] ) . ' names are used by a user here, so their accounts ' .
				'have ' . RemoteUserImporter::CONFLICT_SUFFIX . ' after the name.';
		}

		if ( $accounts['kept'] > 0 ) {
			$notices[] = number_format( $accounts['kept'] ) . ' names cannot be used here, so what they did keeps ' .
				'the prefix.';
		}

		if ( $accounts['conflicts'] > 0 ) {
			$notices[] = number_format( $accounts['conflicts'] ) . ' names have an account that has something ' .
				'credited to it already, so what they did keeps the prefix.';
		}

		if ( $accounts['missing'] > 0 ) {
			$notices[] = number_format( $accounts['missing'] ) . ' names are not of a user of the imported wiki ' .
				'any more, or are hidden, so what they did keeps the prefix.';
		}
	}

	/** @param array<string, int> &$unsupported */
	private function countUnsupported( array &$unsupported, Title $title, RemoteRevision $revision ): void {
		foreach ( $this->writer->findUnsupported( $title, $revision ) as $name ) {
			$unsupported[$name] = ( $unsupported[$name] ?? 0 ) + 1;
		}
	}

	/** Whether an edit is left out, which is so for the pages that Fandom makes for its comments, if asked. */
	private function isSkipped( RemoteRequest $remote, RemoteRevision $revision ): bool {
		return $remote->options->skipComments && str_contains( $revision->title, '@comment-' );
	}

	/** The time to start reading from, as the wiki writes a time, a little before the time that was reached. */
	private function getStart( ?string $reached ): ?string {
		return RemoteSyncTime::getStart( $reached );
	}

	/**
	 * Remembers how far a part was read, if that is further than before.
	 *
	 * @param string $source
	 * @param string $target
	 * @param RemoteSyncKind $kind
	 * @param string $latest The newest time that was read, as the wiki writes it, or empty if there was none.
	 * @param ?string $before How far the part was read before this import.
	 */
	private function remember(
		string $source,
		string $target,
		RemoteSyncKind $kind,
		string $latest,
		?string $before
	): void {
		if ( $latest === '' ) {
			return;
		}

		$reached = (string)wfTimestamp( TimestampFormat::MW, $latest );
		$this->syncState->set( $source, $target, $kind, max( $reached, $before ?? '' ) );
	}
}
