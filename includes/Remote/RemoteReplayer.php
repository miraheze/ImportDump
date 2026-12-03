<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use Throwable;
use function array_flip;
use function array_keys;
use function array_map;
use function array_sum;
use function array_values;
use function count;
use function in_array;
use function is_string;
use function max;
use function str_contains;

/**
 * Brings pages that were imported before up to date with what was done to them on the imported wiki since: that
 * they were moved, deleted, restored, protected, merged or had edits imported into them. The logs say which titles
 * to look at, and each is then made the same as the wiki has it now, so doing it again changes nothing.
 */
class RemoteReplayer {

	/** The types of the logs that say a title has to be looked at. */
	private const array LOG_TYPES = [ 'delete', 'import', 'merge', 'move', 'protect' ];

	/** The actions of the log of deletions after which the edits of a page can have to come back or to go. */
	private const array DELETE_ACTIONS = [ 'delete', 'delete_redir', 'delete_redir2', 'restore' ];

	/** The actions of the log of protections that change what restricts a page. */
	private const array PROTECT_ACTIONS = [ 'protect', 'modify', 'unprotect' ];

	public function __construct(
		private readonly RemoteIdMap $idMap,
		private readonly RemoteLocalPages $localPages,
		private readonly RemoteLogReader $logReader,
		private readonly RemotePageReader $pageReader,
		private readonly RemoteProtectionWriter $protectionWriter,
		private readonly RemoteRevisionReader $revisionReader,
		private readonly RemoteRevisionWriter $revisionWriter,
		private readonly RemoteTitleMapper $titleMapper,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target The database name of the wiki that is imported into.
	 * @param string $since Where to start in the logs, as the wiki writes a time.
	 * @param bool $preserveIds Whether the edits keep the IDs that they have on the imported wiki.
	 * @param ExternalUserNames $userNames
	 * @param callable(string): void $onProgress Called with the time of the lines of the logs that are done, as the
	 *  wiki writes it, so that a replay that stops carries on from there.
	 * @param ?callable(): bool $shouldStop Whether the time of the job is used. It is asked before each title.
	 * @throws RemoteTimeLimitReached If the time is used before every title is done. It can be started again.
	 * @throws RemoteWikiException If the wiki cannot be read any more.
	 */
	public function replay(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		string $since,
		bool $preserveIds,
		ExternalUserNames $userNames,
		callable $onProgress,
		?callable $shouldStop
	): RemoteReplayResult {
		$run = new RemoteReplayRun( $fetcher, $info, $remote, $target, $preserveIds, $userNames );

		// The lines come oldest first, so what was done to a title is looked at in the order that it happened.
		foreach ( $this->logReader->read( $fetcher, $info->apiUrl, null, $since ) as $batch ) {
			$latest = '';
			$touched = [];
			foreach ( $batch['entries'] as $entry ) {
				$latest = max( $latest, $entry->timestamp );
				foreach ( $this->getTouched( $entry ) as [ $namespace, $title, $full ] ) {
					$key = "$namespace:$title";
					$touched[$key] = [
						$namespace,
						$title,
						$full || ( $touched[$key][2] ?? false ),
						$touched[$key][3] ?? $entry->timestamp,
					];
				}
			}

			foreach ( $touched as [ $namespace, $title, $full, $first ] ) {
				if ( $shouldStop !== null && $shouldStop() ) {
					// Everything before the first line about this title is done, so it is where to carry on from.
					$onProgress( $first );
					throw new RemoteTimeLimitReached();
				}

				$this->reconcile( $run, $namespace, $title, $full );
			}

			if ( $latest !== '' ) {
				$onProgress( $latest );
			}
		}

		return new RemoteReplayResult(
			$run->moved,
			$run->archived,
			$run->restored,
			$run->protections,
			$run->merged
		);
	}

	/**
	 * @return list<array{int, string, bool}> The namespace and full title of each page to look at, and whether all
	 *  of its edits are to be read again, in the order to look at them. The title that a page is moved to comes
	 *  before the one that it is moved from, so that the page is in place when its old title is looked at.
	 */
	private function getTouched( RemoteLogEntry $entry ): array {
		if ( $entry->title === '' ) {
			return [];
		}

		$page = [ $entry->namespace, $entry->title ];
		switch ( $entry->type ) {
			case 'move':
				$namespace = $entry->params['target_ns'] ?? $entry->params['new_ns'] ?? null;
				$title = $entry->params['target_title'] ?? $entry->params['new_title'] ?? null;
				if ( $namespace === null || !is_string( $title ) || $title === '' ) {
					return [ [ ...$page, false ] ];
				}

				return [ [ (int)$namespace, $title, false ], [ ...$page, false ] ];
			case 'delete':
				return in_array( $entry->action, self::DELETE_ACTIONS, true ) ? [ [ ...$page, true ] ] : [];
			case 'import':
				return [ [ ...$page, true ] ];
			case 'merge':
				$namespace = $entry->params['dest_ns'] ?? null;
				$title = $entry->params['dest_title'] ?? null;
				if ( $namespace === null || !is_string( $title ) || $title === '' ) {
					return [ [ ...$page, true ] ];
				}

				// The edits are written to the title that they went to, and then taken from the one they left.
				return [ [ (int)$namespace, $title, true ], [ ...$page, true ] ];
			case 'protect':
				return in_array( $entry->action, [ ...self::PROTECT_ACTIONS, 'move_prot' ], true ) ?
					[ [ ...$page, false ] ] :
					[];
			default:
				return [];
		}
	}

	/** Makes what this wiki has at a title the same as what the imported wiki has there now. */
	private function reconcile( RemoteReplayRun $run, int $namespace, string $name, bool $full ): void {
		$remote = $run->remote;
		if (
			( $remote->options->namespaces && !in_array( $namespace, $remote->options->namespaces, true ) ) ||
			( $remote->options->skipComments && str_contains( $name, '@comment-' ) )
		) {
			return;
		}

		$title = $this->titleMapper->map( $namespace, $name, $run->info->namespaces );
		if ( !$title instanceof Title ) {
			return;
		}

		$page = $this->pageReader->findByTitle( $run->fetcher, $run->info->apiUrl, $name );
		if ( $page === null ) {
			return;
		}

		if ( !$page->exists ) {
			$localId = $this->localPages->findId( $title );
			$remoteId = $localId === null ? null : $this->getRemoteId( $run, RemoteIdType::Page, $localId );
			if ( !$this->isWanted( $remote, $remoteId ) ) {
				return;
			}

			// A page that was here before the import, and was not imported, is not for the import to delete.
			if ( $localId !== null && $remoteId !== null ) {
				$this->archive( $run, $localId, $title );
			}
		} else {
			if ( !$this->isWanted( $remote, $page->pageId ) ) {
				return;
			}

			$knownId = $this->idMap->get( $run->remote->apiUrl, $run->target, RemoteIdType::Page, $page->pageId );
			$current = $knownId === null ? null : $this->localPages->getTitle( $knownId );
			if ( $knownId !== null && $current !== null && !$current->equals( $title ) ) {
				// A page is not moved onto a title that the requester could not have written to.
				if ( $this->revisionWriter->mayWrite( $title ) ) {
					$this->move( $run, $knownId, $title );
				} else {
					$this->archive( $run, $knownId, $current );
					$current = null;
				}
			}

			if ( $full || $current === null ) {
				$this->importPage( $run, $page->pageId );
			}
		}

		if ( $remote->options->protections ) {
			$run->protections += $this->protectionWriter->replace( $title, $page->protection );
		}
	}

	/** Whether a page is one of those that were asked for, which all of them are when none were. */
	private function isWanted( RemoteRequest $remote, ?int $remoteId ): bool {
		$wanted = $remote->options->pageIds;
		return !$wanted || ( $remoteId !== null && in_array( $remoteId, $wanted, true ) );
	}

	private function getRemoteId( RemoteReplayRun $run, RemoteIdType $type, int $localId ): ?int {
		return $this->idMap->getRemoteIds( $run->remote->apiUrl, $run->target, $type, [ $localId ] )[$localId] ?? null;
	}

	/** Deletes a page here and keeps its edits in the archive. */
	private function archive( RemoteReplayRun $run, int $pageId, Title $title ): void {
		$source = $run->remote->apiUrl;
		$remotePageId = $this->getRemoteId( $run, RemoteIdType::Page, $pageId );
		$revisionIds = $this->localPages->archive( $pageId, $title );

		$remoteIds = $this->idMap->getRemoteIds( $source, $run->target, RemoteIdType::Revision, $revisionIds );
		$this->idMap->setMany( $source, $run->target, RemoteIdType::Archive, array_flip( $remoteIds ) );
		$this->idMap->forget( $source, $run->target, RemoteIdType::Revision, array_values( $remoteIds ) );
		if ( $remotePageId !== null ) {
			$this->idMap->forget( $source, $run->target, RemoteIdType::Page, [ $remotePageId ] );
		}

		$run->archived++;
	}

	/** Moves a page to a title, and the pages that are in the way to the titles that they have now. */
	private function move( RemoteReplayRun $run, int $pageId, Title $to ): void {
		$parked = [];
		$this->place( $run, $pageId, $to, [], $parked );

		foreach ( $parked as $id => $title ) {
			$this->localPages->setTitle( $id, $title );
		}

		$run->moved++;
	}

	/**
	 * @param RemoteReplayRun $run
	 * @param int $pageId
	 * @param Title $to
	 * @param list<int> $chain The pages that are waiting for the title of the one that is placed.
	 * @param array<int, Title> &$parked The pages that were put aside to break a circle, and where they go.
	 */
	private function place( RemoteReplayRun $run, int $pageId, Title $to, array $chain, array &$parked ): void {
		$other = $this->localPages->findId( $to );
		if ( $other !== null && $other !== $pageId ) {
			$this->clear( $run, $other, $to, [ ...$chain, $pageId ], $parked );
		}

		$this->localPages->setTitle( $pageId, $to );
	}

	/**
	 * Makes a title free by sending the page that has it to where the imported wiki has it.
	 *
	 * @param RemoteReplayRun $run
	 * @param int $pageId
	 * @param Title $at
	 * @param list<int> $chain
	 * @param array<int, Title> &$parked
	 */
	private function clear( RemoteReplayRun $run, int $pageId, Title $at, array $chain, array &$parked ): void {
		$destination = $this->findDestination( $run, $pageId );
		if ( $destination === null || !$this->revisionWriter->mayWrite( $destination ) ) {
			// The wiki does not have the page any more, or this page was never from it.
			$this->archive( $run, $pageId, $at );
			return;
		}

		if ( in_array( $pageId, $chain, true ) ) {
			// Pages that took each other's titles, which none of them can have before another gives it up.
			$aside = Title::makeTitle( $at->getNamespace(), "RequestImport parked $pageId" );
			$this->localPages->setTitle( $pageId, $aside );
			$parked[$pageId] = $destination;
			return;
		}

		$this->place( $run, $pageId, $destination, $chain, $parked );
	}

	/** The title that a page of this wiki has on the imported wiki now, or null if it has none. */
	private function findDestination( RemoteReplayRun $run, int $pageId ): ?Title {
		$remoteId = $this->getRemoteId( $run, RemoteIdType::Page, $pageId );
		if ( $remoteId === null ) {
			return null;
		}

		$page = $this->pageReader->findById( $run->fetcher, $run->info->apiUrl, $remoteId );
		if ( $page === null || !$page->exists ) {
			return null;
		}

		return $this->titleMapper->map( $page->namespace, $page->title, $run->info->namespaces );
	}

	/**
	 * Reads every edit of a page and writes those that this wiki lacks. An edit that is in the archive here, as the
	 * page was deleted, comes out of it, as the page is back.
	 */
	private function importPage( RemoteReplayRun $run, int $remotePageId ): void {
		$source = $run->remote->apiUrl;
		$apiUrl = $run->info->apiUrl;

		foreach ( $this->revisionReader->readPage( $run->fetcher, $apiUrl, $remotePageId ) as $batch ) {
			$ids = array_map( static fn ( RemoteRevision $revision ): int => $revision->id, $batch['revisions'] );
			$live = $this->idMap->getMany( $source, $run->target, RemoteIdType::Revision, $ids );
			$archived = $this->idMap->getMany( $source, $run->target, RemoteIdType::Archive, $ids );

			$back = [];
			foreach ( $archived as $remoteId => $localId ) {
				if ( !isset( $live[$remoteId] ) ) {
					$back[$remoteId] = $localId;
				}
			}

			if ( $back ) {
				$this->localPages->unarchive( array_values( $back ) );
				$this->idMap->forget( $source, $run->target, RemoteIdType::Archive, array_keys( $back ) );
				$run->restored += count( $back );
			}

			$this->write( $run, $batch['revisions'], $live );
			$run->merged += $this->bringTogether( $run, $batch['revisions'], $live );
		}
	}

	/**
	 * Puts the edits that this wiki has on the page that they are on now, which is another one for edits whose
	 * history was merged into a page.
	 *
	 * @param RemoteReplayRun $run
	 * @param list<RemoteRevision> $revisions
	 * @param array<int, int> $live The edits that this wiki had before, by the ID that they have on the imported wiki.
	 * @return int How many edits were put on another page.
	 */
	private function bringTogether( RemoteReplayRun $run, array $revisions, array $live ): int {
		if ( !$live ) {
			return 0;
		}

		$source = $run->remote->apiUrl;
		$pageIds = [];
		foreach ( $revisions as $revision ) {
			if ( isset( $live[$revision->id] ) ) {
				$pageIds[$revision->pageId] = $revision->pageId;
			}
		}

		$pages = $this->idMap->getMany( $source, $run->target, RemoteIdType::Page, array_values( $pageIds ) );
		$where = $this->localPages->getRevisionPages( array_values( $live ) );

		$moves = [];
		$left = [];
		foreach ( $revisions as $revision ) {
			$localRevision = $live[$revision->id] ?? null;
			$destination = $pages[$revision->pageId] ?? null;
			$current = $localRevision === null ? null : ( $where[$localRevision] ?? null );
			if ( $localRevision !== null && $destination !== null && $current !== null && $current !== $destination ) {
				$moves[$destination][] = $localRevision;
				$left[$current] = $current;
			}
		}

		foreach ( $moves as $destination => $ids ) {
			$this->localPages->moveRevisions( $ids, $destination );
			$this->localPages->refreshLatest( $destination );
		}

		foreach ( $left as $pageId ) {
			$this->localPages->refreshLatest( $pageId );
		}

		return array_sum( array_map( count( ... ), $moves ) );
	}

	/**
	 * @param RemoteReplayRun $run
	 * @param list<RemoteRevision> $revisions
	 * @param array<int, int> $live The edits that this wiki has, by the ID that they have on the imported wiki.
	 * @throws Throwable Whatever stopped an edit from being written, once the batch is ended.
	 */
	private function write( RemoteReplayRun $run, array $revisions, array $live ): void {
		$source = $run->remote->apiUrl;
		$missing = [];
		foreach ( $revisions as $revision ) {
			if ( !isset( $live[$revision->id] ) ) {
				$missing[] = $revision;
			}
		}

		if ( !$missing ) {
			return;
		}

		$pages = [];
		$written = [];
		$this->revisionWriter->startBatch(
			$run->preserveIds,
			array_map( static fn ( RemoteRevision $revision ): int => $revision->id, $missing )
		);

		try {
			foreach ( $missing as $revision ) {
				$title = $this->titleMapper->map( $revision->namespace, $revision->title, $run->info->namespaces );
				$result = $title instanceof Title ?
					$this->revisionWriter->write( $title, $revision, $run->preserveIds, $run->userNames ) :
					null;

				if ( $result !== null ) {
					$pages[$revision->pageId] = $result->pageId;
					$written[$revision->id] = $result->revisionId;
				}
			}
		} catch ( Throwable $e ) {
			try {
				$this->revisionWriter->finishBatch();
			} catch ( Throwable ) {
				$this->revisionWriter->abortBatch();
			}

			throw $e;
		}

		$this->revisionWriter->finishBatch();
		$this->idMap->setMany( $source, $run->target, RemoteIdType::Page, $pages );
		$this->idMap->setMany( $source, $run->target, RemoteIdType::Revision, $written );
	}
}
