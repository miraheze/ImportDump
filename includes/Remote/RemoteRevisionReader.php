<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Generator;
use function implode;
use function intdiv;
use function is_array;
use function is_string;

/** Reads the edits of every page of a wiki, oldest first, a few at a time. */
class RemoteRevisionReader {

	/** How many edits one answer has when a wiki does not allow more, which it does not for most logins. */
	public const int BATCH_SIZE = 50;

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param ?string $since Only the edits from this time on, as the wiki writes a time, or null for all of them.
	 * @param list<int> $namespaces Only the edits of pages in these namespaces, or none to read all of them.
	 * @return Generator<int, array{revisions: list<RemoteRevision>, skipped: int}> The edits of each answer, and how
	 *  many of them could not be read.
	 * @throws RemoteWikiException
	 */
	public function read( RemoteFetcher $fetcher, string $apiUrl, ?string $since, array $namespaces ): Generator {
		return $this->readList( $fetcher, $apiUrl, 'allrevisions', 'arv', $since, $namespaces );
	}

	/**
	 * Reads the edits of the pages that were deleted. Only a login that may see deleted text can read them.
	 * All of them are read each time, as a page that was deleted lately can have edits that are much older.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param list<int> $namespaces Only the edits of pages in these namespaces, or none to read all of them.
	 * @return Generator<int, array{revisions: list<RemoteRevision>, skipped: int}> The edits of each answer, and how
	 *  many of them could not be read.
	 * @throws RemoteWikiException
	 */
	public function readDeleted( RemoteFetcher $fetcher, string $apiUrl, array $namespaces ): Generator {
		return $this->readList( $fetcher, $apiUrl, 'alldeletedrevisions', 'adr', null, $namespaces );
	}

	/**
	 * Reads every edit of one page, oldest first. It is for a page that was restored, or that this wiki does not
	 * have, as what comes before the time that an import reached is not read again by the lists.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param int $pageId The ID of the page on the imported wiki.
	 * @return Generator<int, array{revisions: list<RemoteRevision>, skipped: int}> The edits of each answer, and how
	 *  many of them could not be read.
	 * @throws RemoteWikiException
	 */
	public function readPage( RemoteFetcher $fetcher, string $apiUrl, int $pageId ): Generator {
		$limit = 'max';
		$continue = null;

		while ( true ) {
			$params = [
				'prop' => 'revisions',
				'pageids' => $pageId,
				'rvdir' => 'newer',
				'rvlimit' => $limit,
				'rvprop' => 'ids|flags|timestamp|user|comment|content|contentmodel|sha1|tags',
				'rvslots' => '*',
			];

			if ( $continue !== null ) {
				$params['rvcontinue'] = $continue;
			}

			try {
				$response = $this->client->query( $fetcher, $apiUrl, $params );
			} catch ( RemoteWikiException $e ) {
				if ( $e->kind === PreflightProblemKind::BadResponse && $limit !== 1 ) {
					$limit = $limit === 'max' ? self::BATCH_SIZE : intdiv( $limit, 2 );
					continue;
				}

				throw $e;
			}

			$revisions = [];
			$skipped = 0;
			$pages = $response['query']['pages'] ?? [];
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

			$next = $response['continue']['rvcontinue'] ?? null;
			if ( !is_string( $next ) ) {
				return;
			}

			$continue = $next;
		}
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param string $apiUrl
	 * @param string $list The list to read, which is the same for the edits of pages that exist and that do not.
	 * @param string $prefix What the parameters of that list start with.
	 * @param ?string $since Only the edits from this time on, or null for all of them.
	 * @param list<int> $namespaces Only the edits of pages in these namespaces, or none to read all of them.
	 * @return Generator<int, array{revisions: list<RemoteRevision>, skipped: int}>
	 * @throws RemoteWikiException
	 */
	private function readList(
		RemoteFetcher $fetcher,
		string $apiUrl,
		string $list,
		string $prefix,
		?string $since,
		array $namespaces
	): Generator {
		// The most that the wiki allows this login, which is more for a login with high API limits.
		$limit = 'max';
		$continue = null;

		while ( true ) {
			$params = [
				'list' => $list,
				"{$prefix}dir" => 'newer',
				"{$prefix}limit" => $limit,
				"{$prefix}prop" => 'ids|flags|timestamp|user|comment|content|contentmodel|sha1|tags',
				"{$prefix}slots" => '*',
			];

			if ( $since !== null ) {
				$params["{$prefix}start"] = $since;
			}

			if ( $namespaces ) {
				$params["{$prefix}namespace"] = implode( '|', $namespaces );
			}

			if ( $continue !== null ) {
				$params["{$prefix}continue"] = $continue;
			}

			try {
				$response = $this->client->query( $fetcher, $apiUrl, $params );
			} catch ( RemoteWikiException $e ) {
				// An answer that is too big or that failed can work with fewer edits in it.
				if ( $e->kind === PreflightProblemKind::BadResponse && $limit !== 1 ) {
					$limit = $limit === 'max' ? self::BATCH_SIZE : intdiv( $limit, 2 );
					continue;
				}

				throw $e;
			}

			$revisions = [];
			$skipped = 0;
			$pages = $response['query'][$list] ?? [];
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

			$next = $response['continue']["{$prefix}continue"] ?? null;
			if ( !is_string( $next ) ) {
				return;
			}

			$continue = $next;
		}
	}
}
