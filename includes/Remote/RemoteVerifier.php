<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\User\ExternalUserNames;
use Wikimedia\Rdbms\IConnectionProvider;
use function is_array;

/**
 * Checks an import against the wiki that it came from. It compares how much of everything was imported with how much
 * the wiki says it has, and then compares the edits, the files with each of their versions, and what is kept next to
 * them one by one. What is compared is read from the wiki again, so it is a check of what is here and not of what the
 * import meant to do. Only the edits that this wiki lacks are put back, and nothing else is changed.
 */
class RemoteVerifier {

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteExtrasChecker $extrasChecker,
		private readonly RemoteFileChecker $fileChecker,
		private readonly RemoteIdMap $idMap,
		private readonly RemoteRevisionChecker $revisionChecker,
		private readonly RemoteUserChecker $userChecker,
		private readonly RemoteWikiClient $client,
	) {
	}

	/**
	 * Never throws because of the wiki, as a check that cannot be finished is not a reason to fail an import.
	 * What could not be checked is left at 0, and the error says why.
	 *
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target
	 * @param bool $preserveIds Whether the edits that are put back keep the IDs that they have on the wiki.
	 * @param ExternalUserNames $userNames
	 * @param ?callable(): bool $shouldStop Whether the time of the job is used, which is asked after each batch.
	 * @throws RemoteTimeLimitReached If the time is used before the check is done. It can be started again.
	 */
	public function verify(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		bool $preserveIds,
		ExternalUserNames $userNames,
		?callable $shouldStop
	): RemoteVerification {
		$source = $remote->apiUrl;
		$revisionsImported = $this->idMap->count( $source, $target, RemoteIdType::Revision ) +
			$this->idMap->count( $source, $target, RemoteIdType::Archive );
		$pagesImported = $this->idMap->count( $source, $target, RemoteIdType::Page );

		$revisionsExpected = $info->revisions;
		$pagesExpected = $info->pages;
		$filesExpected = $info->files;
		$error = '';

		try {
			$statistics = $this->client->query( $fetcher, $info->apiUrl, [
				'meta' => 'siteinfo',
				'siprop' => 'statistics',
			] )['query']['statistics'] ?? [];

			if ( is_array( $statistics ) ) {
				$revisionsExpected = (int)( $statistics['edits'] ?? $revisionsExpected );
				$pagesExpected = (int)( $statistics['pages'] ?? $pagesExpected );
				$filesExpected = (int)( $statistics['images'] ?? $filesExpected );
			}
		} catch ( RemoteWikiException $e ) {
			$error = $e->kind->value;
		}

		$options = $remote->options;
		$checks = [ $this->run(
			'Edits',
			fn (): RemoteCheckResult => $this->revisionChecker->check(
				$fetcher,
				$info,
				$remote,
				$target,
				$preserveIds,
				$userNames,
				$shouldStop
			)
		) ];

		if ( $options->deleted ) {
			$checks[] = $this->run(
				'Deleted edits',
				fn (): RemoteCheckResult => $this->extrasChecker->checkDeletedEdits( $fetcher, $info, $remote, $target )
			);
		}

		$checks[] = $this->run(
			'File versions',
			fn (): RemoteCheckResult => $this->fileChecker->check( $fetcher, $info, $remote, $target, $shouldStop )
		);

		if ( $options->logs ) {
			$checks[] = $this->run(
				'Log lines',
				fn (): RemoteCheckResult => $this->extrasChecker->checkLogs(
					$fetcher,
					$info,
					$remote,
					$target,
					$shouldStop
				)
			);
		}

		if ( $options->stubUsers ) {
			$checks[] = $this->run(
				'Account names',
				fn (): RemoteCheckResult => $this->userChecker->check( $fetcher, $info, $remote, $target )
			);
		}

		if ( $options->protections ) {
			$checks[] = $this->run(
				'Protections',
				fn (): RemoteCheckResult => $this->extrasChecker->checkProtections( $fetcher, $info, $remote )
			);
		}

		if ( $options->interwiki ) {
			$checks[] = $this->run(
				'Interwiki',
				fn (): RemoteCheckResult => $this->extrasChecker->checkInterwiki( $fetcher, $info, $remote )
			);
		}

		if ( $options->abuseFilters ) {
			$filters = $this->run(
				'Abuse filters',
				fn (): ?RemoteCheckResult => $this->extrasChecker->checkAbuseFilters(
					$fetcher,
					$info,
					$remote,
					$target
				)
			);

			if ( $filters !== null ) {
				$checks[] = $filters;
			}
		}

		return new RemoteVerification(
			$revisionsExpected,
			$revisionsImported,
			$pagesExpected,
			$pagesImported,
			$filesExpected,
			$this->countFiles(),
			$checks,
			$error
		);
	}

	/**
	 * @template T of ?RemoteCheckResult
	 * @param string $name
	 * @param callable(): T $check
	 * @return T|RemoteCheckResult A comparison that could not be made, if the wiki could not be read.
	 */
	private function run( string $name, callable $check ): ?RemoteCheckResult {
		try {
			return $check();
		} catch ( RemoteWikiException $e ) {
			return RemoteCheckResult::newFailed( $name, $e->kind->value );
		}
	}

	private function countFiles(): int {
		return (int)$this->connectionProvider->getReplicaDatabase()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'image' )
			->caller( __METHOD__ )
			->fetchField();
	}
}
