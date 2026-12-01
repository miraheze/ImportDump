<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Generator;
use function intdiv;
use function is_array;
use function is_string;

/** Reads the edits of every page of a wiki, oldest first, a few at a time. */
class RemoteRevisionReader {

	/** How many edits one answer has, which is the most that a wiki gives together with their text. */
	public const int BATCH_SIZE = 50;

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @return Generator<int, array{revisions: list<RemoteRevision>, skipped: int}> The edits of each answer, and how
	 *  many of them could not be read.
	 * @throws RemoteWikiException
	 */
	public function read( RemoteFetcher $fetcher, string $apiUrl ): Generator {
		$limit = self::BATCH_SIZE;
		$continue = null;

		while ( true ) {
			$params = [
				'list' => 'allrevisions',
				'arvdir' => 'newer',
				'arvlimit' => $limit,
				'arvprop' => 'ids|flags|timestamp|user|comment|content|contentmodel|sha1|tags',
				'arvslots' => '*',
			];

			if ( $continue !== null ) {
				$params['arvcontinue'] = $continue;
			}

			try {
				$response = $this->client->query( $fetcher, $apiUrl, $params );
			} catch ( RemoteWikiException $e ) {
				// An answer that is too big or that failed can work with fewer edits in it.
				if ( $e->kind === PreflightProblemKind::BadResponse && $limit > 1 ) {
					$limit = intdiv( $limit, 2 );
					continue;
				}

				throw $e;
			}

			$revisions = [];
			$skipped = 0;
			$pages = $response['query']['allrevisions'] ?? [];
			foreach ( is_array( $pages ) ? $pages : [] as $page ) {
				if ( !is_array( $page ) || !is_array( $page['revisions'] ?? null ) ) {
					continue;
				}

				foreach ( $page['revisions'] as $data ) {
					$revision = is_array( $data ) ? RemoteRevision::newFromApi( $page, $data ) : null;
					if ( $revision === null ) {
						$skipped++;
						continue;
					}

					$revisions[] = $revision;
				}
			}

			yield [ 'revisions' => $revisions, 'skipped' => $skipped ];

			$next = $response['continue']['arvcontinue'] ?? null;
			if ( !is_string( $next ) ) {
				return;
			}

			$continue = $next;
		}
	}
}
