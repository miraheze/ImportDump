<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\Title;
use function array_keys;
use function array_map;
use function in_array;

/** Imports what is kept next to the pages: what restricts them, interwiki prefixes and abuse filters. */
class RemoteExtrasImporter {

	/** The name that the wiki gives the Abuse Filter extension. */
	private const string ABUSE_FILTER_EXTENSION = 'Abuse Filter';

	public function __construct(
		private readonly RemoteAbuseFilterReader $abuseFilterReader,
		private readonly ?RemoteAbuseFilterWriter $abuseFilterWriter,
		private readonly RemoteIdMap $idMap,
		private readonly RemoteInterwikiReader $interwikiReader,
		private readonly RemoteInterwikiWriter $interwikiWriter,
		private readonly RemoteProtectionReader $protectionReader,
		private readonly RemoteProtectionWriter $protectionWriter,
		private readonly RemoteTitleMapper $titleMapper,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target
	 * @param bool $preserveIds Whether what is added keeps the ID that it has on the imported wiki.
	 * @param callable(): void $onBatch Called after each batch has been written, which is the time to commit.
	 * @param list<string> &$notices What was left out, which this adds to.
	 * @throws RemoteWikiException If the wiki cannot be read any more.
	 */
	public function import(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		bool $preserveIds,
		callable $onBatch,
		array &$notices
	): RemoteExtrasResult {
		$protections = [ 0, 0 ];
		if ( $remote->options->protections ) {
			$protections = $this->importProtections( $fetcher, $info, $remote, $onBatch );
		}

		$interwiki = [ 0, 0 ];
		if ( $remote->options->interwiki ) {
			$interwiki = $this->importInterwiki( $fetcher, $info, $remote, $onBatch );
		}

		$filters = [ 0, 0 ];
		if ( $remote->options->abuseFilters ) {
			try {
				$filters = $this->importAbuseFilters( $fetcher, $info, $remote, $target, $preserveIds, $onBatch );
			} catch ( RemoteWikiException $e ) {
				if ( $e->kind !== PreflightProblemKind::PermissionDenied ) {
					throw $e;
				}

				$notices[] = 'The abuse filters were left out, as the wiki does not let them be read: ' .
					$e->getMessage() . '. A login that may view them can import them.';
			}
		}

		return new RemoteExtrasResult(
			$filters[0],
			$filters[1],
			$interwiki[0],
			$interwiki[1],
			$protections[0],
			$protections[1]
		);
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param callable(): void $onBatch
	 * @return array{int, int} How many restrictions were put on pages and titles, and how many had none put on.
	 */
	private function importProtections(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		callable $onBatch
	): array {
		$added = 0;
		$skipped = 0;

		if ( $remote->options->pageIds ) {
			$batches = [ $this->protectionReader->readByPageIds( $fetcher, $info->apiUrl, $remote->options->pageIds ) ];
		} else {
			$batches = [];
			foreach ( array_keys( $info->namespaces ) as $id ) {
				$wanted = !$remote->options->namespaces || in_array( $id, $remote->options->namespaces, true );
				if ( $id >= 0 && $wanted ) {
					$batches[] = $this->protectionReader->readPages( $fetcher, $info->apiUrl, $id );
				}
			}

			$batches[] = $this->protectionReader->readTitles( $fetcher, $info->apiUrl );
		}

		foreach ( $batches as $generator ) {
			foreach ( $generator as $batch ) {
				$skipped += $batch['skipped'];
				foreach ( $batch['protections'] as $protection ) {
					$namespaces = $remote->options->namespaces;
					if ( $namespaces && !in_array( $protection->namespace, $namespaces, true ) ) {
						continue;
					}

					$title = $this->titleMapper->map( $protection->namespace, $protection->title, $info->namespaces );
					$count = $title instanceof Title ? $this->protectionWriter->write( $title, $protection ) : 0;
					if ( $count === 0 ) {
						$skipped++;
						continue;
					}

					$added += $count;
				}

				$onBatch();
			}
		}

		return [ $added, $skipped ];
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param callable(): void $onBatch
	 * @return array{int, int} How many prefixes were added, and how many were not.
	 */
	private function importInterwiki(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		callable $onBatch
	): array {
		$read = $this->interwikiReader->read( $fetcher, $info->apiUrl );

		$added = 0;
		$skipped = $read['skipped'];
		foreach ( $read['interwikis'] as $interwiki ) {
			// Only the links to the same wiki in other languages are wanted, if asked.
			if ( $remote->options->interlanguage && !$interwiki->interlanguage ) {
				continue;
			}

			if ( $this->interwikiWriter->write( $interwiki ) ) {
				$added++;
			} else {
				$skipped++;
			}
		}

		$onBatch();
		return [ $added, $skipped ];
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target
	 * @param bool $preserveIds
	 * @param callable(): void $onBatch
	 * @return array{int, int} How many filters were added, and how many were not.
	 */
	private function importAbuseFilters(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		bool $preserveIds,
		callable $onBatch
	): array {
		// A wiki without the extension has no filters to read, and a wiki that does not have it here has nowhere
		// to put them.
		if ( $this->abuseFilterWriter === null || !in_array( self::ABUSE_FILTER_EXTENSION, $info->extensions, true ) ) {
			return [ 0, 0 ];
		}

		$added = 0;
		$skipped = 0;
		foreach ( $this->abuseFilterReader->read( $fetcher, $info->apiUrl ) as $batch ) {
			$skipped += $batch['skipped'];

			$known = $this->idMap->getMany(
				$remote->apiUrl,
				$target,
				RemoteIdType::AbuseFilter,
				array_map( static fn ( RemoteAbuseFilter $filter ): int => $filter->id, $batch['filters'] )
			);

			$written = [];
			foreach ( $batch['filters'] as $filter ) {
				if ( isset( $known[$filter->id] ) ) {
					continue;
				}

				$id = $this->abuseFilterWriter->write( $filter, $preserveIds );
				if ( $id === null ) {
					$skipped++;
					continue;
				}

				$written[$filter->id] = $id;
				$added++;
			}

			$onBatch();
			$this->idMap->setMany( $remote->apiUrl, $target, RemoteIdType::AbuseFilter, $written );
		}

		return [ $added, $skipped ];
	}
}
