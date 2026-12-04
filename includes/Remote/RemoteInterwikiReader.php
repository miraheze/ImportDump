<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;

/** Reads the interwiki prefixes of a wiki that lead to other wikis, which is all but its own. */
class RemoteInterwikiReader {

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @return array{interwikis: list<RemoteInterwiki>, skipped: int}
	 * @throws RemoteWikiException
	 */
	public function read( RemoteFetcher $fetcher, string $apiUrl ): array {
		$response = $this->client->query( $fetcher, $apiUrl, [
			'meta' => 'siteinfo',
			'siprop' => 'interwikimap',
			'sifilteriw' => '!local',
		] );

		$interwikis = [];
		$skipped = 0;
		$rows = $response['query']['interwikimap'] ?? [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$interwiki = is_array( $row ) ? RemoteInterwiki::newFromApi( $row ) : null;
			if ( $interwiki === null ) {
				$skipped++;
				continue;
			}

			$interwikis[] = $interwiki;
		}

		return [ 'interwikis' => $interwikis, 'skipped' => $skipped ];
	}
}
