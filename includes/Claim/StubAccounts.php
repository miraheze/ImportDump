<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Claim;

use MediaWiki\User\User;
use MediaWiki\User\UserNameUtils;
use MediaWiki\User\UserRigorOptions;
use Wikimedia\Rdbms\IConnectionProvider;

/** Tells the accounts that an import made and nobody has taken over from the others. */
class StubAccounts {

	public function __construct(
		private readonly ?CentralAuthClaimer $centralAuth,
		private readonly IConnectionProvider $connectionProvider,
		private readonly UserNameUtils $userNameUtils,
	) {
	}

	/**
	 * Whether an account can be made with a name for the user of an imported wiki. The name has to be usable here,
	 * which it is not if it is reserved, and with CentralAuth no global account or other unattached account can have
	 * it, as the user of that account could not log in here with an account here that is not theirs.
	 */
	public function canTakeName( string $name ): bool {
		return $this->userNameUtils->getCanonical( $name, UserRigorOptions::RIGOR_USABLE ) !== false &&
			( $this->centralAuth === null || $this->centralAuth->isNameFree( $name ) );
	}

	/**
	 * Whether an account has no password and is not a temporary one, and no global account that it is tied to has
	 * one either.
	 */
	public function isUnclaimed( int $userId, string $name, bool $fromPrimary ): bool {
		$db = $fromPrimary ?
			$this->connectionProvider->getPrimaryDatabase() :
			$this->connectionProvider->getReplicaDatabase();

		$found = $db->newSelectQueryBuilder()
			->select( '1' )
			->from( 'user' )
			->where( [ 'user_id' => $userId, 'user_password' => '', 'user_is_temp' => 0 ] )
			->caller( __METHOD__ )
			->fetchField();

		return (bool)$found && ( $this->centralAuth === null || $this->centralAuth->isUnclaimed( $name ) );
	}

	/**
	 * Makes the global account of a stub, so that the name is kept for the user while nobody has taken it over.
	 * Without CentralAuth there is nothing to make.
	 */
	public function registerGlobally( User $user ): bool {
		return $this->centralAuth === null || $this->centralAuth->registerStub( $user );
	}
}
