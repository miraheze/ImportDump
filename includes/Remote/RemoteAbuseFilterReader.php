<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Generator;
use function is_array;
use function is_int;
use function is_string;

/** Reads the filters of the Abuse Filter extension of a wiki. */
class RemoteAbuseFilterReader {

	/** How many filters one answer has. */
	public const int BATCH_SIZE = 100;

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @return Generator<int, array{filters: list<RemoteAbuseFilter>, skipped: int}>
	 * @throws RemoteWikiException
	 */
	public function read( RemoteFetcher $fetcher, string $apiUrl ): Generator {
		$continue = null;

		do {
			$params = [
				'list' => 'abusefilters',
				'abflimit' => self::BATCH_SIZE,
				'abfprop' => 'id|description|pattern|actions|comments|status|private',
			];

			if ( $continue !== null ) {
				$params['abfstartid'] = $continue;
			}

			$response = $this->client->query( $fetcher, $apiUrl, $params );

			$filters = [];
			$skipped = 0;
			$rows = $response['query']['abusefilters'] ?? [];
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$filter = is_array( $row ) ? RemoteAbuseFilter::newFromApi( $row ) : null;
				if ( $filter === null ) {
					$skipped++;
					continue;
				}

				$filters[] = $filter;
			}

			yield [ 'filters' => $filters, 'skipped' => $skipped ];

			$next = $response['continue']['abfstartid'] ?? null;
			$continue = is_string( $next ) || is_int( $next ) ? $next : null;
		} while ( $continue !== null );
	}
}
