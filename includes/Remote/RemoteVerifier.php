<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Revision\RevisionStore;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Timestamp\TimestampFormat;
use function array_chunk;
use function array_keys;
use function array_slice;
use function count;
use function implode;
use function is_array;
use function is_string;
use function wfTimestamp;
use const NS_FILE;

/**
 * Checks an import against the wiki that it came from, by comparing how much of everything was imported with how
 * much the wiki says it has, and by comparing a spread of edits one by one. It reads, and changes nothing.
 */
class RemoteVerifier {

	/** How many edits are compared one by one. */
	public const int SAMPLE_SIZE = 25;

	/** How many differences are kept to be shown. */
	private const int MAX_MISMATCHES = 20;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteFileReader $fileReader,
		private readonly RemoteIdMap $idMap,
		private readonly RemoteWikiClient $client,
		private readonly RevisionStore $revisionStore,
	) {
	}

	/**
	 * Never throws because of the wiki, as a check that cannot be finished is not a reason to fail an import.
	 * What could not be checked is left at 0, and the error says why.
	 */
	public function verify(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		string $source,
		string $target
	): RemoteVerification {
		$revisionsImported = $this->idMap->count( $source, $target, RemoteIdType::Revision ) +
			$this->idMap->count( $source, $target, RemoteIdType::Archive );
		$pagesImported = $this->idMap->count( $source, $target, RemoteIdType::Page );

		$revisionsExpected = $info->revisions;
		$pagesExpected = $info->pages;
		$filesExpected = 0;
		$filesPresent = 0;
		$sampled = 0;
		$matched = 0;
		$mismatches = [];
		$error = '';

		try {
			$statistics = $this->client->query( $fetcher, $info->apiUrl, [
				'meta' => 'siteinfo',
				'siprop' => 'statistics',
			] )['query']['statistics'] ?? [];

			if ( is_array( $statistics ) ) {
				$revisionsExpected = (int)( $statistics['edits'] ?? $revisionsExpected );
				$pagesExpected = (int)( $statistics['pages'] ?? $pagesExpected );
			}

			[ $filesExpected, $filesPresent ] = $this->checkFiles( $fetcher, $info->apiUrl );
			[ $sampled, $matched, $mismatches ] = $this->checkSample( $fetcher, $info->apiUrl, $source, $target );
		} catch ( RemoteWikiException $e ) {
			$error = $e->kind->value;
		}

		return new RemoteVerification(
			$revisionsExpected,
			$revisionsImported,
			$pagesExpected,
			$pagesImported,
			$filesExpected,
			$filesPresent,
			$sampled,
			$matched,
			$mismatches,
			$error
		);
	}

	/**
	 * @return array{int, int} How many files the wiki lists, and how many of them this wiki has.
	 * @throws RemoteWikiException
	 */
	private function checkFiles( RemoteFetcher $fetcher, string $apiUrl ): array {
		$expected = 0;
		$present = 0;
		$names = [];

		foreach ( $this->fileReader->listNames( $fetcher, $apiUrl, null ) as $name ) {
			$expected++;
			$title = Title::makeTitleSafe( NS_FILE, $name );
			if ( $title !== null ) {
				$names[] = $title->getDBkey();
			}

			if ( count( $names ) >= RemoteFileReader::BATCH_SIZE ) {
				$present += $this->countFiles( $names );
				$names = [];
			}
		}

		return [ $expected, $present + $this->countFiles( $names ) ];
	}

	/** @param list<string> $names */
	private function countFiles( array $names ): int {
		if ( !$names ) {
			return 0;
		}

		return (int)$this->connectionProvider->getReplicaDatabase()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'image' )
			->where( [ 'img_name' => $names ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * @return array{int, int, list<string>} How many edits were compared, how many were the same, and what differed.
	 * @throws RemoteWikiException
	 */
	private function checkSample( RemoteFetcher $fetcher, string $apiUrl, string $source, string $target ): array {
		$sample = $this->idMap->sample( $source, $target, RemoteIdType::Revision, self::SAMPLE_SIZE );

		$sampled = 0;
		$matched = 0;
		$mismatches = [];
		foreach ( array_chunk( array_keys( $sample ), 50 ) as $remoteIds ) {
			$response = $this->client->query( $fetcher, $apiUrl, [
				'prop' => 'revisions',
				'revids' => implode( '|', $remoteIds ),
				'rvprop' => 'ids|timestamp|sha1',
			] );

			$pages = $response['query']['pages'] ?? [];
			foreach ( is_array( $pages ) ? $pages : [] as $page ) {
				$revisions = is_array( $page ) && is_array( $page['revisions'] ?? null ) ? $page['revisions'] : [];
				foreach ( $revisions as $revision ) {
					$remoteId = is_array( $revision ) ? (int)( $revision['revid'] ?? 0 ) : 0;
					if ( !is_array( $revision ) || !isset( $sample[$remoteId] ) ) {
						continue;
					}

					$sampled++;
					$problem = $this->compare( $remoteId, $sample[$remoteId], $revision );
					if ( $problem === null ) {
						$matched++;
					} elseif ( count( $mismatches ) < self::MAX_MISMATCHES ) {
						$mismatches[] = $problem;
					}
				}
			}
		}

		return [ $sampled, $matched, array_slice( $mismatches, 0, self::MAX_MISMATCHES ) ];
	}

	/**
	 * @param int $remoteId
	 * @param int $localId
	 * @param array<string, mixed> $remote
	 * @return ?string What differs, or null if the edit is the same.
	 */
	private function compare( int $remoteId, int $localId, array $remote ): ?string {
		$local = $this->revisionStore->getRevisionById( $localId, IDBAccessObject::READ_LATEST );
		if ( $local === null ) {
			return "Edit $remoteId is not on this wiki as edit $localId";
		}

		$timestamp = wfTimestamp( TimestampFormat::MW, (string)( $remote['timestamp'] ?? '' ) );
		if ( $timestamp !== false && $timestamp !== $local->getTimestamp() ) {
			return "Edit $remoteId was made at a different time";
		}

		$sha1 = is_string( $remote['sha1'] ?? null ) ? $remote['sha1'] : '';
		if ( $sha1 !== '' && !RemoteHash::matches( $local->getSha1(), $sha1 ) ) {
			return "Edit $remoteId has different text";
		}

		return null;
	}
}
