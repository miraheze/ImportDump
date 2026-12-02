<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\User\UserFactory;
use Miraheze\RequestImport\Claim\StubAccounts;
use function array_chunk;
use function array_keys;
use function count;

/**
 * Checks that the accounts that an import made have the names that their users have on the imported wiki now, and gives
 * the ones that nobody took over the name that is right. An account that was taken over is the user's to name, and an
 * account is not renamed to a name that is in use.
 */
class RemoteUserChecker {

	/** How many examples of what differs are kept. */
	private const int MAX_EXAMPLES = 20;

	/** How many accounts are looked up at once. */
	private const int BATCH_SIZE = 500;

	public function __construct(
		private readonly RemoteIdMap $idMap,
		private readonly RemoteUserImporter $importer,
		private readonly RemoteUserReader $reader,
		private readonly StubAccounts $stubAccounts,
		private readonly UserFactory $userFactory,
	) {
	}

	/** @throws RemoteWikiException */
	public function check(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target
	): RemoteCheckResult {
		$pairs = $this->idMap->getAllPairs( $remote->apiUrl, $target, RemoteIdType::User );

		$checked = 0;
		$problems = 0;
		$repaired = 0;
		$examples = [];

		foreach ( array_chunk( array_keys( $pairs ), self::BATCH_SIZE ) as $chunk ) {
			$names = $this->reader->lookupNames( $fetcher, $info->apiUrl, $chunk );

			foreach ( $chunk as $remoteId ) {
				if ( !isset( $names[$remoteId] ) ) {
					continue;
				}

				$checked++;
				$user = $this->userFactory->newFromId( $pairs[$remoteId] );
				if ( !$user->isRegistered() ) {
					$problems++;
					$examples = $this->addExample(
						$examples,
						"The account of {$names[$remoteId]} is not on this wiki"
					);
					continue;
				}

				$name = $user->getName();
				if ( $name === $names[$remoteId] ) {
					continue;
				}

				// A user that took over the account has the name that they chose.
				if ( !$this->stubAccounts->isUnclaimed( $user->getId(), $name, true ) ) {
					continue;
				}

				if ( $this->importer->renameStub( $user->getId(), $name, $names[$remoteId] ) ) {
					$repaired++;
					$examples = $this->addExample( $examples, "$name was renamed to {$names[$remoteId]}" );
					continue;
				}

				// An account with the suffix waits for the name to be free, which is not a problem.
				if ( $name === $names[$remoteId] . RemoteUserImporter::CONFLICT_SUFFIX ) {
					continue;
				}

				$problems++;
				$examples = $this->addExample( $examples, "$name is {$names[$remoteId]} on the imported wiki" );
			}
		}

		return new RemoteCheckResult( 'Account names', $checked, $problems, $repaired, $examples, '' );
	}

	/**
	 * @param list<string> $examples
	 * @return list<string>
	 */
	private function addExample( array $examples, string $example ): array {
		if ( count( $examples ) < self::MAX_EXAMPLES ) {
			$examples[] = $example;
		}

		return $examples;
	}
}
