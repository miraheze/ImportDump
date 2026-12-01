<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use function array_map;
use function count;
use function max;

/** Reads the pages and their history of a wiki from its address, and makes them on this wiki. */
class RemoteImporter {

	/** The options that this can import. The others are asked for on a request, but are not done yet. */
	public const array SUPPORTED_OPTIONS = [ 'deleted', 'logs', 'preserveids' ];

	public function __construct(
		private readonly RemoteCredentialStore $credentialStore,
		private readonly RemoteFileImporter $fileImporter,
		private readonly RemoteIdMap $idMap,
		private readonly RemoteLogReader $logReader,
		private readonly RemoteLogWriter $logWriter,
		private readonly RemoteRevisionReader $reader,
		private readonly RemoteRevisionWriter $writer,
		private readonly RemoteTitleMapper $titleMapper,
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param int $requestId
	 * @param RemoteRequest $remote
	 * @param string $target The database name of the wiki to import into, which is this one.
	 * @param string $userPrefix The prefix of the names of users that are not on this wiki.
	 * @param callable(int, int): void $onBatch Called after each batch has been written, with how many edits
	 *  are done and how many there are, and which is the time to commit.
	 * @throws RemoteWikiException If the wiki cannot be read.
	 */
	public function import(
		int $requestId,
		RemoteRequest $remote,
		string $target,
		string $userPrefix,
		callable $onBatch
	): RemoteImportResult {
		$credentials = $this->credentialStore->get( $requestId );
		if ( $credentials === null && $this->credentialStore->getUsername( $requestId ) !== null ) {
			throw new RemoteWikiException(
				PreflightProblemKind::LoginFailed,
				'The login of the request cannot be read, so the wiki cannot be logged in to'
			);
		}

		$info = $this->client->connect( $remote->apiUrl, $credentials );
		$fetcher = $this->client->openReader( $info->apiUrl, $credentials );
		$userNames = new ExternalUserNames( $userPrefix, true );
		$preserveIds = $remote->options->preserveIds;

		$total = max( $info->revisions, 1 );
		$done = 0;
		$added = 0;
		$skipped = 0;

		foreach ( $this->reader->read( $fetcher, $info->apiUrl ) as $batch ) {
			$skipped += $batch['skipped'];

			$known = $this->idMap->getMany(
				$remote->apiUrl,
				$target,
				RemoteIdType::Revision,
				array_map( static fn ( RemoteRevision $revision ): int => $revision->id, $batch['revisions'] )
			);

			$pages = [];
			$revisions = [];
			foreach ( $batch['revisions'] as $revision ) {
				if ( isset( $known[$revision->id] ) ) {
					continue;
				}

				$title = $this->titleMapper->map( $revision->namespace, $revision->title, $info->namespaces );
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
			}

			$done += count( $batch['revisions'] ) + $batch['skipped'];

			// The edits are saved before they are remembered. An edit that is written twice after a crash
			// is found again by its time and text.
			$onBatch( min( $done, $total ), $total );

			$this->idMap->setMany( $remote->apiUrl, $target, RemoteIdType::Page, $pages );
			$this->idMap->setMany( $remote->apiUrl, $target, RemoteIdType::Revision, $revisions );
		}

		$deletedAdded = 0;
		$deletedSkipped = 0;
		if ( $remote->options->deleted ) {
			foreach ( $this->reader->readDeleted( $fetcher, $info->apiUrl ) as $batch ) {
				$deletedSkipped += $batch['skipped'];

				$known = $this->idMap->getMany(
					$remote->apiUrl,
					$target,
					RemoteIdType::Archive,
					array_map( static fn ( RemoteRevision $revision ): int => $revision->id, $batch['revisions'] )
				);

				$archived = [];
				foreach ( $batch['revisions'] as $revision ) {
					if ( isset( $known[$revision->id] ) ) {
						continue;
					}

					$title = $this->titleMapper->map( $revision->namespace, $revision->title, $info->namespaces );
					$written = $title instanceof Title ?
						$this->writer->writeDeleted( $title, $revision, $preserveIds, $userNames ) :
						null;

					if ( $written === null ) {
						$deletedSkipped++;
						continue;
					}

					$archived[$revision->id] = $written->revisionId;
					if ( $written->added ) {
						$deletedAdded++;
					}
				}

				$onBatch( $total, $total );
				$this->idMap->setMany( $remote->apiUrl, $target, RemoteIdType::Archive, $archived );
			}
		}

		$filesAdded = 0;
		$filesSkipped = 0;
		if ( $info->files > 0 ) {
			$files = $this->fileImporter->import(
				$fetcher,
				$info->apiUrl,
				$info->namespaces,
				$userNames,
				static function () use ( $onBatch, $total ): void {
					$onBatch( $total, $total );
				}
			);

			$filesAdded = $files['added'];
			$filesSkipped = $files['skipped'];
		}

		$logsAdded = 0;
		$logsSkipped = 0;
		if ( $remote->options->logs ) {
			foreach ( RemoteLogParams::TYPES as $type ) {
				foreach ( $this->logReader->read( $fetcher, $info->apiUrl, $type ) as $batch ) {
					$logsSkipped += $batch['skipped'];

					$known = $this->idMap->getMany(
						$remote->apiUrl,
						$target,
						RemoteIdType::Log,
						array_map( static fn ( RemoteLogEntry $entry ): int => $entry->id, $batch['entries'] )
					);

					$logs = [];
					foreach ( $batch['entries'] as $entry ) {
						if ( isset( $known[$entry->id] ) ) {
							continue;
						}

						$title = $this->titleMapper->map( $entry->namespace, $entry->title, $info->namespaces );
						if ( !$title instanceof Title ) {
							$logsSkipped++;
							continue;
						}

						$logs[$entry->id] = $this->logWriter->write( $title, $entry, $preserveIds, $userNames );
						$logsAdded++;
					}

					$onBatch( $total, $total );
					$this->idMap->setMany( $remote->apiUrl, $target, RemoteIdType::Log, $logs );
				}
			}
		}

		return new RemoteImportResult(
			$added,
			$skipped,
			$deletedAdded,
			$deletedSkipped,
			$filesAdded,
			$filesSkipped,
			$logsAdded,
			$logsSkipped
		);
	}
}
