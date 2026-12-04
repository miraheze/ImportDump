<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Revision\SlotRecord;
use MediaWiki\Storage\NameTableStore;
use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use Throwable;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function array_flip;
use function array_keys;
use function array_values;
use function count;
use function max;
use function str_contains;
use function wfTimestamp;

/**
 * Compares every edit of the wiki that was imported with the edits of this wiki, by their time and the hash of
 * their text, and puts back the edits that this wiki lacks. The edits that were compared before are not compared
 * again, other than those of the last day before, so that a check that was stopped carries on.
 */
class RemoteRevisionChecker {

	/** How many differences are kept to be shown. */
	private const int MAX_EXAMPLES = 20;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteIdMap $idMap,
		private readonly RemoteRevisionReader $reader,
		private readonly RemoteRevisionWriter $writer,
		private readonly RemoteSyncState $syncState,
		private readonly RemoteTitleMapper $titleMapper,
		private readonly NameTableStore $slotRoleStore,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target
	 * @param bool $preserveIds
	 * @param ExternalUserNames $userNames
	 * @param ?callable(): bool $shouldStop Whether the time of the job is used, which is asked after each batch.
	 * @throws RemoteWikiException If the wiki cannot be read.
	 * @throws RemoteTimeLimitReached If the time is used before every edit is compared. It can be started again.
	 */
	public function check(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		bool $preserveIds,
		ExternalUserNames $userNames,
		?callable $shouldStop
	): RemoteCheckResult {
		$source = $remote->apiUrl;
		$before = $this->syncState->get( $source, $target, RemoteSyncKind::RevisionCheck );
		$pageIds = $remote->options->pageIds ? array_flip( $remote->options->pageIds ) : null;

		$checked = 0;
		$problems = 0;
		$repaired = 0;
		$examples = [];
		$latest = '';

		$batches = $this->reader->readHeaders(
			$fetcher,
			$info->apiUrl,
			RemoteSyncTime::getStart( $before ),
			$remote->options->namespaces
		);

		foreach ( $batches as $headers ) {
			$wanted = [];
			foreach ( $headers as $header ) {
				$latest = max( $latest, $header['timestamp'] );
				if (
					( $pageIds !== null && !isset( $pageIds[$header['pageId']] ) ) ||
					( $remote->options->skipComments && str_contains( $header['title'], '@comment-' ) )
				) {
					continue;
				}

				$wanted[$header['id']] = $header;
			}

			$mapped = $this->idMap->getMany( $source, $target, RemoteIdType::Revision, array_keys( $wanted ) );
			$local = $this->findLocal( array_values( $mapped ) );

			$missing = [];
			$empty = [];
			foreach ( $wanted as $id => $header ) {
				$checked++;
				$localId = $mapped[$id] ?? null;
				$row = $localId === null ? null : ( $local[$localId] ?? null );
				if ( $row === null ) {
					$missing[] = $id;
					continue;
				}

				$problem = $this->compare( $id, $header, $row );
				if ( $problem === null ) {
					continue;
				}

				// An edit that is empty here but not there is one that an export left without its text.
				if (
					$row['size'] === 0 &&
					$row['sha1'] !== null &&
					$header['sha1'] !== '' &&
					!RemoteHash::matches( $row['sha1'], $header['sha1'] )
				) {
					$empty[$id] = $problem;
					continue;
				}

				$problems++;
				$examples = $this->addExample( $examples, $problem );
			}

			if ( $empty ) {
				$replaced = $this->fillIn( $fetcher, $info, $userNames, $empty, $mapped );
				$repaired += count( $replaced );
				foreach ( $empty as $id => $problem ) {
					if ( !isset( $replaced[$id] ) ) {
						$problems++;
					}

					$examples = $this->addExample(
						$examples,
						isset( $replaced[$id] ) ? "Edit $id was empty, and was given the text of the wiki" : $problem
					);
				}
			}

			if ( $missing ) {
				$put = $this->putBack( $fetcher, $info, $remote, $target, $preserveIds, $userNames, $missing );
				$repaired += count( $put );
				foreach ( $missing as $id ) {
					$text = isset( $put[$id] ) ?
						"Edit $id was not on this wiki, and was put back" :
						"Edit $id is not on this wiki, and could not be put back";

					if ( !isset( $put[$id] ) ) {
						$problems++;
					}

					$examples = $this->addExample( $examples, $text );
				}
			}

			// What was compared is saved, so that a job that carries on does not start again.
			if ( $latest !== '' ) {
				$reached = max( (string)wfTimestamp( TimestampFormat::MW, $latest ), $before ?? '' );
				$this->syncState->set( $source, $target, RemoteSyncKind::RevisionCheck, $reached );
			}

			if ( $shouldStop !== null && $shouldStop() ) {
				throw new RemoteTimeLimitReached( $info->files );
			}
		}

		return new RemoteCheckResult( 'Edits', $checked, $problems, $repaired, $examples, '' );
	}

	/**
	 * @param list<int> $ids The IDs of edits on this wiki.
	 * @return array<int, array{timestamp: string, size: int, sha1: ?string}> By ID, for the edits that this wiki has.
	 */
	private function findLocal( array $ids ): array {
		if ( !$ids ) {
			return [];
		}

		$roleId = $this->slotRoleStore->acquireId( SlotRecord::MAIN );
		$dbr = $this->connectionProvider->getPrimaryDatabase();
		$result = $dbr->newSelectQueryBuilder()
			->select( [ 'rev_id', 'rev_len', 'rev_timestamp', 'content_sha1' ] )
			->from( 'revision' )
			->leftJoin( 'slots', null, [ 'slot_revision_id = rev_id', 'slot_role_id = ' . (int)$roleId ] )
			->leftJoin( 'content', null, 'content_id = slot_content_id' )
			->where( [ 'rev_id' => $ids ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$rows = [];
		foreach ( $result as $row ) {
			$rows[(int)$row->rev_id] = [
				'timestamp' => (string)wfTimestamp( TimestampFormat::MW, $row->rev_timestamp ),
				'size' => (int)$row->rev_len,
				'sha1' => $row->content_sha1 === null ? null : (string)$row->content_sha1,
			];
		}

		return $rows;
	}

	/**
	 * @param int $id
	 * @param array{timestamp: string, sha1: string} $header
	 * @param array{timestamp: string, size: int, sha1: ?string} $row
	 * @return ?string What differs, or null if the edit is the same.
	 */
	private function compare( int $id, array $header, array $row ): ?string {
		if ( wfTimestamp( TimestampFormat::MW, $header['timestamp'] ) !== $row['timestamp'] ) {
			return "Edit $id was made at a different time";
		}

		// An edit with hidden text has no hash to compare, and an edit that was left empty has none here.
		$hash = $row['sha1'];
		if ( $header['sha1'] !== '' && $hash !== null && !RemoteHash::matches( $hash, $header['sha1'] ) ) {
			return "Edit $id has different text";
		}

		return null;
	}

	/**
	 * Gives edits that are empty here the text that the imported wiki has for them.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param RemoteWikiInfo $info
	 * @param ExternalUserNames $userNames
	 * @param array<int, string> $empty What differs, by the ID that each edit has on the imported wiki.
	 * @param array<int, int> $mapped The IDs on this wiki, by the ID on the imported wiki.
	 * @return array<int, int> The ID on this wiki, by the ID on the imported wiki, of the edits that were written.
	 * @throws RemoteWikiException If the wiki limits the requests.
	 */
	private function fillIn(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		ExternalUserNames $userNames,
		array $empty,
		array $mapped
	): array {
		try {
			$read = $this->reader->readByIds( $fetcher, $info->apiUrl, array_keys( $empty ) );
		} catch ( RemoteWikiException $e ) {
			if ( $e->kind === PreflightProblemKind::RateLimited ) {
				throw $e;
			}

			return [];
		}

		$replaced = [];
		foreach ( $read as $revision ) {
			$localId = $mapped[$revision->id] ?? null;
			$title = $this->titleMapper->map( $revision->namespace, $revision->title, $info->namespaces );
			if ( !isset( $empty[$revision->id] ) || $localId === null || !$title instanceof Title ) {
				continue;
			}

			if ( $this->writer->replace( $title, $revision, $localId, $userNames ) ) {
				$replaced[$revision->id] = $localId;
			}
		}

		return $replaced;
	}

	/**
	 * Makes the edits that this wiki lacks, as they are made when they are imported.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target
	 * @param bool $preserveIds Whether the edits keep the IDs that they have on the imported wiki.
	 * @param ExternalUserNames $userNames
	 * @param list<int> $ids The IDs that the edits have on the imported wiki.
	 * @return array<int, int> The ID on this wiki, by the ID on the imported wiki, of the edits that were put back.
	 * @throws RemoteWikiException If the wiki limits the requests.
	 */
	private function putBack(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		bool $preserveIds,
		ExternalUserNames $userNames,
		array $ids
	): array {
		try {
			$read = $this->reader->readByIds( $fetcher, $info->apiUrl, $ids );
		} catch ( RemoteWikiException $e ) {
			// A wiki that cannot give the edits now is asked again by the next check, but one that limits the
			// requests is not asked any more.
			if ( $e->kind === PreflightProblemKind::RateLimited ) {
				throw $e;
			}

			return [];
		}

		$pages = [];
		$revisions = [];

		$this->writer->startBatch( $preserveIds, $ids );
		try {
			foreach ( $read as $revision ) {
				$title = $this->titleMapper->map( $revision->namespace, $revision->title, $info->namespaces );
				$written = $title instanceof Title ?
					$this->writer->write( $title, $revision, $preserveIds, $userNames ) :
					null;

				if ( $written !== null ) {
					$pages[$revision->pageId] = $written->pageId;
					$revisions[$revision->id] = $written->revisionId;
				}
			}

			$this->writer->finishBatch();
		} catch ( RemoteIdCollision ) {
			// The ID that the edit has is used by another edit here, so the edit cannot be kept as it is.
			$this->writer->abortBatch();
			return [];
		} catch ( Throwable $e ) {
			$this->writer->abortBatch();
			throw $e;
		}

		$this->idMap->setMany( $remote->apiUrl, $target, RemoteIdType::Page, $pages );
		$this->idMap->setMany( $remote->apiUrl, $target, RemoteIdType::Revision, $revisions );

		return $revisions;
	}

	/**
	 * @param list<string> $examples
	 * @return list<string>
	 */
	private function addExample( array $examples, string $example ): array {
		if ( count( $examples ) < self::MAX_EXAMPLES ) {
			$examples[] = $example;
		}

		return $examples;
	}
}
