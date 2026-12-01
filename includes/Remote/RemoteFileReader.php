<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Generator;
use function array_chunk;
use function array_merge;
use function array_reverse;
use function implode;
use function is_array;
use function is_int;
use function is_string;
use function str_contains;
use function substr;
use function strpos;
use const NS_FILE;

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
	 * Finds the files that are the pages with these IDs, and leaves out the pages that are not files.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param list<int> $pageIds
	 * @return Generator<int, string> The name of each file, without its namespace.
	 * @throws RemoteWikiException
	 */
	public function listNamesByPageIds( RemoteFetcher $fetcher, string $apiUrl, array $pageIds ): Generator {
		foreach ( array_chunk( $pageIds, 50 ) as $chunk ) {
			$response = $this->client->query( $fetcher, $apiUrl, [
				'prop' => 'info',
				'pageids' => implode( '|', $chunk ),
			] );

			$pages = $response['query']['pages'] ?? [];
			foreach ( is_array( $pages ) ? $pages : [] as $page ) {
				$name = is_array( $page ) ? $this->getFileName( $page ) : null;
				if ( $name !== null ) {
					yield $name;
				}
			}
		}
	}

	/**
	 * Reads the versions of files that were deleted. Only a login that may see deleted files can read them.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @return Generator<int, array{files: list<RemoteDeletedFile>, skipped: int}> The versions of each answer, and
	 *  how many could not be read. They come by the name of the file, and then oldest first.
	 * @throws RemoteWikiException
	 */
	public function readDeleted( RemoteFetcher $fetcher, string $apiUrl ): Generator {
		$continue = [];

		do {
			$response = $this->client->query( $fetcher, $apiUrl, array_merge( [
				'list' => 'filearchive',
				'falimit' => self::BATCH_SIZE,
				'faprop' => 'sha1|timestamp|user|size|dimensions|description|mime|mediatype|bitdepth',
			], $continue ) );

			$files = [];
			$skipped = 0;
			$entries = $response['query']['filearchive'] ?? [];
			foreach ( is_array( $entries ) ? $entries : [] as $entry ) {
				$file = is_array( $entry ) ? RemoteDeletedFile::newFromApi( $entry ) : null;
				if ( $file === null ) {
					$skipped++;
					continue;
				}

				$files[] = $file;
			}

			yield [ 'files' => $files, 'skipped' => $skipped ];

			$continue = $this->getContinue( $response );
		} while ( $continue !== [] );
	}

	/**
	 * Reads every version of every file in a way that is light, to compare them with the files of this wiki.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param ?string $since Only the files with a version from this time on, as the wiki writes a time, or null for
	 *  all of them. The files come oldest first, as for listNames.
	 * @return Generator<int, list<array{name: string, pageId: int, timestamp: string, sha1: string, size: int,
	 *  old: bool}>> The versions of each answer. A version is old if it is not the current one of its file.
	 * @throws RemoteWikiException
	 */
	public function readVersionHeaders( RemoteFetcher $fetcher, string $apiUrl, ?string $since ): Generator {
		$order = [ 'gaisort' => 'timestamp', 'gaidir' => 'ascending' ];
		if ( $since !== null ) {
			$order['gaistart'] = $since;
		}

		$continue = [];

		do {
			$response = $this->client->query( $fetcher, $apiUrl, array_merge( [
				'generator' => 'allimages',
				'gailimit' => self::BATCH_SIZE,
				'prop' => 'imageinfo',
				'iiprop' => 'timestamp|sha1|size|archivename',
				'iilimit' => 'max',
			], $order, $continue ) );

			$headers = [];
			$pages = $response['query']['pages'] ?? [];
			foreach ( is_array( $pages ) ? $pages : [] as $page ) {
				$name = is_array( $page ) ? $this->getFileName( $page ) : null;
				if ( $name === null || !is_array( $page['imageinfo'] ?? null ) ) {
					continue;
				}

				foreach ( $page['imageinfo'] as $info ) {
					if (
						!is_array( $info ) ||
						!is_string( $info['timestamp'] ?? null ) ||
						( $info['filemissing'] ?? false ) === true
					) {
						continue;
					}

					$headers[] = [
						'name' => $name,
						'pageId' => (int)( $page['pageid'] ?? 0 ),
						'timestamp' => $info['timestamp'],
						'sha1' => (string)( $info['sha1'] ?? '' ),
						'size' => is_int( $info['size'] ?? null ) ? $info['size'] : 0,
						'old' => isset( $info['archivename'] ),
					];
				}
			}

			yield $headers;

			$continue = $this->getContinue( $response );
		} while ( $continue !== [] );
	}

	/** @param array<string, mixed> $page */
	private function getFileName( array $page ): ?string {
		if ( ( $page['ns'] ?? null ) !== NS_FILE || !is_string( $page['title'] ?? null ) ) {
			return null;
		}

		// The name of the namespace can be anything, so it is cut off at its colon.
		$colon = strpos( $page['title'], ':' );
		$name = $colon === false ? $page['title'] : substr( $page['title'], $colon + 1 );
		return $name === '' || str_contains( $name, "\n" ) ? null : $name;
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
