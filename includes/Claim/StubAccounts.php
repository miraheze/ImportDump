<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Claim;

use Wikimedia\Rdbms\IConnectionProvider;

/** Tells the accounts that an import made and nobody has taken over from the others. */
class StubAccounts {

	public function __construct(
		private readonly ?CentralAuthClaimer $centralAuth,
		private readonly IConnectionProvider $connectionProvider,
	) {
	}

	/** Whether an account has no password and is not a temporary one, and is not tied to a global account. */
	public function isUnclaimed( int $userId, string $name, bool $fromPrimary = false ): bool {
		$db = $fromPrimary ?
			$this->connectionProvider->getPrimaryDatabase() :
			$this->connectionProvider->getReplicaDatabase();

		$found = $db->newSelectQueryBuilder()
			->select( '1' )
			->from( 'user' )
			->where( [ 'user_id' => $userId, 'user_password' => '', 'user_is_temp' => 0 ] )
			->caller( __METHOD__ )
			->fetchField();

		return (bool)$found && ( $this->centralAuth === null || !$this->centralAuth->isAttached( $name ) );
	}
}
