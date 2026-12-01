<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Generator;
use function array_chunk;
use function array_merge;
use function implode;
use function is_array;

/** Reads what restricts the pages of a wiki, and the titles that it does not let be created. */
class RemoteProtectionReader {

	/** How many pages or titles one answer has. */
	public const int BATCH_SIZE = 500;

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * Reads the pages of a namespace that have an edit, move or upload restriction.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @return Generator<int, array{protections: list<RemoteProtection>, skipped: int}>
	 * @throws RemoteWikiException
	 */
	public function readPages( RemoteFetcher $fetcher, string $apiUrl, int $namespace ): Generator {
		$continue = [];

		do {
			$response = $this->client->query( $fetcher, $apiUrl, array_merge( [
				'generator' => 'allpages',
				'gapnamespace' => $namespace,
				'gapprtype' => 'edit|move|upload',
				'gaplimit' => self::BATCH_SIZE,
				'prop' => 'info',
				'inprop' => 'protection',
			], $continue ) );

			$protections = [];
			$skipped = 0;
			$pages = $response['query']['pages'] ?? [];
			foreach ( is_array( $pages ) ? $pages : [] as $page ) {
				$protection = is_array( $page ) ? RemoteProtection::newFromPage( $page ) : null;
				if ( $protection === null ) {
					$skipped++;
					continue;
				}

				$protections[] = $protection;
			}

			yield [ 'protections' => $protections, 'skipped' => $skipped ];

			$continue = RemoteContinue::fromResponse( $response );
		} while ( $continue !== [] );
	}

	/**
	 * Reads what restricts the pages with these IDs, and leaves out those that have none.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param list<int> $pageIds
	 * @return Generator<int, array{protections: list<RemoteProtection>, skipped: int}>
	 * @throws RemoteWikiException
	 */
	public function readByPageIds( RemoteFetcher $fetcher, string $apiUrl, array $pageIds ): Generator {
		foreach ( array_chunk( $pageIds, 50 ) as $chunk ) {
			$response = $this->client->query( $fetcher, $apiUrl, [
				'prop' => 'info',
				'inprop' => 'protection',
				'pageids' => implode( '|', $chunk ),
			] );

			$protections = [];
			$pages = $response['query']['pages'] ?? [];
			foreach ( is_array( $pages ) ? $pages : [] as $page ) {
				$protection = is_array( $page ) ? RemoteProtection::newFromPage( $page ) : null;
				if ( $protection !== null ) {
					$protections[] = $protection;
				}
			}

			yield [ 'protections' => $protections, 'skipped' => 0 ];
		}
	}

	/**
	 * Reads the titles that cannot be created by everyone.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @return Generator<int, array{protections: list<RemoteProtection>, skipped: int}>
	 * @throws RemoteWikiException
	 */
	public function readTitles( RemoteFetcher $fetcher, string $apiUrl ): Generator {
		$continue = [];

		do {
			$response = $this->client->query( $fetcher, $apiUrl, array_merge( [
				'list' => 'protectedtitles',
				'ptlimit' => self::BATCH_SIZE,
				'ptprop' => 'timestamp|level|expiry|comment',
			], $continue ) );

			$protections = [];
			$skipped = 0;
			$rows = $response['query']['protectedtitles'] ?? [];
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$protection = is_array( $row ) ? RemoteProtection::newFromTitle( $row ) : null;
				if ( $protection === null ) {
					$skipped++;
					continue;
				}

				$protections[] = $protection;
			}

			yield [ 'protections' => $protections, 'skipped' => $skipped ];

			$continue = RemoteContinue::fromResponse( $response );
		} while ( $continue !== [] );
	}
}
