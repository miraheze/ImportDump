<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\Title;
use function array_keys;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function ksort;
use const NS_MEDIAWIKI;
use const NS_USER;

/**
 * Finds the pages of a wiki that can only be imported by someone with more rights, before anything is imported, so
 * that the requester can get the rights first. Only the pages of the namespaces where such pages are found are read,
 * and only as many as a few answers hold, so a page that is not found here can still be left out by the import.
 */
class RemoteRightsChecker {

	/** How many pages are asked for at once. */
	private const int LIMIT = 500;

	/** How many answers are read for a namespace, so that a big wiki does not keep the requester waiting. */
	private const int MAX_REQUESTS = 6;

	/** How many pages are kept as examples of each right. */
	private const int EXAMPLES = 5;

	public function __construct(
		private readonly RemoteWikiClient $client,
		private readonly RemotePageRights $pageRights,
		private readonly RemoteTitleMapper $titleMapper,
	) {
	}

	/**
	 * Never throws because of the wiki, as a check that cannot be made is not a reason to refuse a request. What was
	 * read before the problem is kept.
	 *
	 * @param RemoteWikiInfo $info
	 * @param ?RemoteCredentials $credentials The login to read the wiki with, or null to read it without.
	 * @return array<string, list<string>> The rights that pages of the wiki need, each with some of those pages.
	 */
	public function find( RemoteWikiInfo $info, ?RemoteCredentials $credentials ): array {
		$found = [];

		try {
			$fetcher = $this->client->openReader( $info->apiUrl, $credentials );

			// The interface and the scripts of users are only found by the titles of the pages, so these are listed.
			foreach ( [ NS_MEDIAWIKI, NS_USER ] as $namespace ) {
				$this->scan( $fetcher, $info, $namespace, self::MAX_REQUESTS, self::LIMIT, $found );
			}

			// Any page of a namespace that is protected needs its rights, so one is enough to know.
			foreach ( array_keys( $this->pageRights->getProtectedNamespaces() ) as $namespace ) {
				if ( $namespace !== NS_MEDIAWIKI && isset( $info->namespaces[$namespace] ) ) {
					$this->scan( $fetcher, $info, $namespace, 1, 1, $found );
				}
			}
		} catch ( RemoteWikiException ) {
			// What could be read is enough to warn with.
		}

		ksort( $found );
		return $found;
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param int $namespace
	 * @param int $requests The most answers to read.
	 * @param int $limit How many pages to ask for in each.
	 * @param array<string, list<string>> &$found The rights that were found, which this adds to.
	 * @throws RemoteWikiException
	 */
	private function scan(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		int $namespace,
		int $requests,
		int $limit,
		array &$found
	): void {
		$continue = null;
		for ( $request = 0; $request < $requests; $request++ ) {
			$params = [ 'list' => 'allpages', 'apnamespace' => $namespace, 'aplimit' => $limit ];
			if ( $continue !== null ) {
				$params['apcontinue'] = $continue;
			}

			$response = $this->client->query( $fetcher, $info->apiUrl, $params );
			$pages = $response['query']['allpages'] ?? [];
			foreach ( is_array( $pages ) ? $pages : [] as $page ) {
				$title = $this->mapPage( $page, $namespace, $info );
				if ( $title === null ) {
					continue;
				}

				foreach ( $this->pageRights->getRequiredRights( $title ) as $right ) {
					$found[$right] ??= [];
					$name = $title->getPrefixedText();
					if ( count( $found[$right] ) < self::EXAMPLES && !in_array( $name, $found[$right], true ) ) {
						$found[$right][] = $name;
					}
				}
			}

			$next = $response['continue']['apcontinue'] ?? null;
			if ( !is_string( $next ) ) {
				return;
			}

			$continue = $next;
		}
	}

	private function mapPage( mixed $page, int $namespace, RemoteWikiInfo $info ): ?Title {
		if ( !is_array( $page ) || !is_string( $page['title'] ?? null ) ) {
			return null;
		}

		$ns = is_int( $page['ns'] ?? null ) ? $page['ns'] : $namespace;
		return $this->titleMapper->map( $ns, $page['title'], $info->namespaces );
	}
}
