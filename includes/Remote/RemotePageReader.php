<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;

/** Asks a wiki about one page at a time, for what it is now. */
class RemotePageReader {

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param string $title The full title, as the wiki writes it.
	 * @return ?RemotePageInfo Null if the wiki does not say.
	 * @throws RemoteWikiException
	 */
	public function findByTitle( RemoteFetcher $fetcher, string $apiUrl, string $title ): ?RemotePageInfo {
		return $this->find( $fetcher, $apiUrl, [ 'titles' => $title ] );
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param int $pageId
	 * @return ?RemotePageInfo Null if the wiki does not say.
	 * @throws RemoteWikiException
	 */
	public function findById( RemoteFetcher $fetcher, string $apiUrl, int $pageId ): ?RemotePageInfo {
		return $this->find( $fetcher, $apiUrl, [ 'pageids' => $pageId ] );
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param string $apiUrl
	 * @param array<string, string|int> $which
	 * @return ?RemotePageInfo Null if the wiki does not say.
	 * @throws RemoteWikiException
	 */
	private function find( RemoteFetcher $fetcher, string $apiUrl, array $which ): ?RemotePageInfo {
		$response = $this->client->query( $fetcher, $apiUrl, $which + [ 'prop' => 'info', 'inprop' => 'protection' ] );
		$page = $response['query']['pages'][0] ?? null;

		return is_array( $page ) ? RemotePageInfo::newFromApi( $page ) : null;
	}
}
