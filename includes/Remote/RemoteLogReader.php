<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Generator;
use function intdiv;
use function is_array;
use function is_string;

/** Reads the lines of a log of a wiki, oldest first, a few at a time. */
class RemoteLogReader {

	/** How many lines one answer has. */
	public const int BATCH_SIZE = 500;

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param ?string $type Only the lines of this type, or null for all of them.
	 * @param ?string $since Only the lines from this time on, as the wiki writes a time, or null for all of them.
	 * @return Generator<int, array{entries: list<RemoteLogEntry>, skipped: int}> The lines of each answer, and how
	 *  many of them could not be read.
	 * @throws RemoteWikiException
	 */
	public function read( RemoteFetcher $fetcher, string $apiUrl, ?string $type, ?string $since ): Generator {
		$limit = self::BATCH_SIZE;
		$continue = null;

		while ( true ) {
			$params = [
				'list' => 'logevents',
				'ledir' => 'newer',
				'lelimit' => $limit,
				'leprop' => 'ids|title|type|user|timestamp|comment|details|tags',
			];

			if ( $type !== null ) {
				$params['letype'] = $type;
			}

			if ( $since !== null ) {
				$params['lestart'] = $since;
			}

			if ( $continue !== null ) {
				$params['lecontinue'] = $continue;
			}

			try {
				$response = $this->client->query( $fetcher, $apiUrl, $params );
			} catch ( RemoteWikiException $e ) {
				if ( $e->kind === PreflightProblemKind::BadResponse && $limit > 1 ) {
					$limit = intdiv( $limit, 2 );
					continue;
				}

				throw $e;
			}

			$entries = [];
			$skipped = 0;
			$events = $response['query']['logevents'] ?? [];
			foreach ( is_array( $events ) ? $events : [] as $event ) {
				$entry = is_array( $event ) ? RemoteLogEntry::newFromApi( $event ) : null;
				if ( $entry === null ) {
					$skipped++;
					continue;
				}

				$entries[] = $entry;
			}

			yield [ 'entries' => $entries, 'skipped' => $skipped ];

			$next = $response['continue']['lecontinue'] ?? null;
			if ( !is_string( $next ) ) {
				return;
			}

			$continue = $next;
		}
	}
}
