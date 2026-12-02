<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Generator;
use function array_chunk;
use function array_merge;
use function implode;
use function is_array;
use function is_int;
use function is_string;

/** Reads users of a wiki by their names or IDs, the members of its groups, and its blocks. */
class RemoteUserReader {

	/** How many blocks one answer has. */
	public const int BATCH_SIZE = 500;

	/** How many users one answer has, which is the most that a wiki gives to a user that is not a bot. */
	private const int USER_BATCH_SIZE = 50;

	public function __construct(
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl The address of the API to read.
	 * @param list<string> $names
	 * @return array<string, RemoteUser> By the name that the wiki gives them. A name that is not of a user, or that is
	 *  hidden, is left out.
	 * @throws RemoteWikiException
	 */
	public function lookupUsers( RemoteFetcher $fetcher, string $apiUrl, array $names ): array {
		$users = [];
		foreach ( array_chunk( $names, self::USER_BATCH_SIZE ) as $chunk ) {
			$response = $this->client->query( $fetcher, $apiUrl, [
				'list' => 'users',
				'ususers' => implode( '|', $chunk ),
				'usprop' => 'registration|editcount|groupmemberships',
			] );

			$rows = $response['query']['users'] ?? [];
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$user = is_array( $row ) ? RemoteUser::newFromApi( $row ) : null;
				if ( $user !== null ) {
					$users[$user->name] = $user;
				}
			}
		}

		return $users;
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl The address of the API to read.
	 * @param list<int> $ids
	 * @return array<int, string> The names that the users have now, by their IDs. An ID that is not of a user is left
	 *  out.
	 * @throws RemoteWikiException
	 */
	public function lookupNames( RemoteFetcher $fetcher, string $apiUrl, array $ids ): array {
		$names = [];
		foreach ( array_chunk( $ids, self::USER_BATCH_SIZE ) as $chunk ) {
			$response = $this->client->query( $fetcher, $apiUrl, [
				'list' => 'users',
				'ususerids' => implode( '|', $chunk ),
			] );

			$rows = $response['query']['users'] ?? [];
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				if ( is_array( $row ) && is_int( $row['userid'] ?? null ) && is_string( $row['name'] ?? null ) &&
					( $row['hidden'] ?? false ) === false
				) {
					$names[$row['userid']] = $row['name'];
				}
			}
		}

		return $names;
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @return list<string> The names of the groups that the wiki has.
	 * @throws RemoteWikiException
	 */
	public function readGroupNames( RemoteFetcher $fetcher, string $apiUrl ): array {
		$response = $this->client->query( $fetcher, $apiUrl, [
			'meta' => 'siteinfo',
			'siprop' => 'usergroups',
		] );

		$names = [];
		$rows = $response['query']['usergroups'] ?? [];
		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			if ( is_array( $row ) && is_string( $row['name'] ?? null ) ) {
				$names[] = $row['name'];
			}
		}

		return $names;
	}

	/**
	 * Each group is read on its own, as a wiki gives the users that are in all of the groups that are asked for.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @return Generator<int, list<string>> The names of the users that are in the group, a batch at a time.
	 * @throws RemoteWikiException
	 */
	public function readGroupMembers( RemoteFetcher $fetcher, string $apiUrl, string $group ): Generator {
		$continue = [];

		do {
			$response = $this->client->query( $fetcher, $apiUrl, array_merge( [
				'list' => 'allusers',
				'augroup' => $group,
				'aulimit' => self::USER_BATCH_SIZE,
			], $continue ) );

			$names = [];
			$rows = $response['query']['allusers'] ?? [];
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				if ( is_array( $row ) && is_string( $row['name'] ?? null ) ) {
					$names[] = $row['name'];
				}
			}

			if ( $names ) {
				yield $names;
			}

			$continue = RemoteContinue::fromResponse( $response );
		} while ( $continue !== [] );
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @return Generator<int, array{blocks: list<RemoteBlock>, skipped: int}>
	 * @throws RemoteWikiException
	 */
	public function readBlocks( RemoteFetcher $fetcher, string $apiUrl ): Generator {
		$continue = [];

		do {
			$response = $this->client->query( $fetcher, $apiUrl, array_merge( [
				'list' => 'blocks',
				'bklimit' => self::BATCH_SIZE,
				'bkprop' => 'user|userid|by|timestamp|expiry|reason|range|flags|restrictions',
			], $continue ) );

			$blocks = [];
			$skipped = 0;
			$rows = $response['query']['blocks'] ?? [];
			foreach ( is_array( $rows ) ? $rows : [] as $row ) {
				$block = is_array( $row ) ? RemoteBlock::newFromApi( $row ) : null;
				if ( $block === null ) {
					$skipped++;
					continue;
				}

				$blocks[] = $block;
			}

			yield [ 'blocks' => $blocks, 'skipped' => $skipped ];

			$continue = RemoteContinue::fromResponse( $response );
		} while ( $continue !== [] );
	}
}
