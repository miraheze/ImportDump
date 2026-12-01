<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Generator;
use function array_merge;
use function array_reverse;
use function is_array;
use function is_int;
use function is_string;

/** Reads which files a wiki has and every version of each of them. */
class RemoteFileReader {

	/** How many files or versions one answer has. */
	public const int BATCH_SIZE = 500;

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param ?string $since Only the files with a version from this time on, as the wiki writes a time, or null
	 *  for all of them. A new version of a file makes the file newer, which is how those are found. The files
	 *  come oldest first.
	 * @return Generator<int, string> The name of each file, without its namespace.
	 * @throws RemoteWikiException
	 */
	public function listNames( RemoteFetcher $fetcher, string $apiUrl, ?string $since ): Generator {
		// The files come oldest first, so that an import that stops can carry on from the time it reached.
		$order = [ 'aisort' => 'timestamp', 'aidir' => 'ascending' ];
		if ( $since !== null ) {
			$order['aistart'] = $since;
		}
		$continue = [];

		do {
			$response = $this->client->query(
				$fetcher,
				$apiUrl,
				array_merge( [ 'list' => 'allimages', 'ailimit' => self::BATCH_SIZE ], $order, $continue )
			);

			$images = $response['query']['allimages'] ?? [];
			foreach ( is_array( $images ) ? $images : [] as $image ) {
				if ( is_array( $image ) && is_string( $image['name'] ?? null ) && $image['name'] !== '' ) {
					yield $image['name'];
				}
			}

			$continue = $this->getContinue( $response );
		} while ( $continue !== [] );
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param string $apiUrl
	 * @param string $namespaceName The name of the file namespace on the imported wiki.
	 * @param string $name
	 * @return array{versions: list<RemoteFileVersion>, skipped: int} The versions of the file, oldest first, and
	 *  how many could not be read.
	 * @throws RemoteWikiException
	 */
	public function getVersions( RemoteFetcher $fetcher, string $apiUrl, string $namespaceName, string $name ): array {
		$versions = [];
		$skipped = 0;
		$continue = [];

		do {
			$response = $this->client->query( $fetcher, $apiUrl, array_merge( [
				'prop' => 'imageinfo',
				'titles' => "$namespaceName:$name",
				'iilimit' => self::BATCH_SIZE,
				'iiprop' => 'timestamp|user|comment|url|size|sha1|mime|mediatype',
			], $continue ) );

			$pages = $response['query']['pages'] ?? [];
			foreach ( is_array( $pages ) ? $pages : [] as $page ) {
				if ( !is_array( $page ) || !is_array( $page['imageinfo'] ?? null ) ) {
					continue;
				}

				foreach ( $page['imageinfo'] as $info ) {
					$version = is_array( $info ) ? RemoteFileVersion::newFromApi( $name, $info ) : null;
					if ( $version === null ) {
						$skipped++;
						continue;
					}

					$versions[] = $version;
				}
			}

			$continue = $this->getContinue( $response );
		} while ( $continue !== [] );

		// The wiki gives the newest version first.
		return [ 'versions' => array_reverse( $versions ), 'skipped' => $skipped ];
	}

	/**
	 * @param array<string, mixed> $response
	 * @return array<string, string|int>
	 */
	private function getContinue( array $response ): array {
		$continue = [];
		foreach ( is_array( $response['continue'] ?? null ) ? $response['continue'] : [] as $key => $value ) {
			if ( is_string( $value ) || is_int( $value ) ) {
				$continue[(string)$key] = $value;
			}
		}

		return $continue;
	}
}
