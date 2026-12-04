<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Claim;

use MediaWiki\Extension\AntiSpoof\SpoofUser;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\User\User;
use MediaWiki\User\UserNameUtils;
use MediaWiki\User\UserRigorOptions;
use Wikimedia\Rdbms\IConnectionProvider;

/** Tells the accounts that an import made and nobody has taken over from the others. */
class StubAccounts {

	public function __construct(
		private readonly ?CentralAuthClaimer $centralAuth,
		private readonly ExtensionRegistry $extensionRegistry,
		private readonly IConnectionProvider $connectionProvider,
		private readonly UserNameUtils $userNameUtils,
	) {
	}

	/**
	 * Whether an account can be made with a name for the user of an imported wiki. The name has to be usable here,
	 * which it is not if it is reserved, and with CentralAuth no global account that someone has or other unattached
	 * account can have it, as the user of that account could not log in here with an account here that is not theirs.
	 * A global account that a stub left behind does not count.
	 */
	public function canTakeName( string $name ): bool {
		return $this->userNameUtils->getCanonical( $name, UserRigorOptions::RIGOR_USABLE ) !== false &&
			( $this->centralAuth === null || $this->centralAuth->canMakeStub( $name ) );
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
	 * Keeps the name of a stub for the user while nobody has taken it over. With CentralAuth that is a global account
	 * that the stub is tied to, so the stub does not depend on the support for accounts that are not. Without it only
	 * the name is recorded, if AntiSpoof is loaded, as the accounts that are made the usual way are.
	 *
	 * @param User $user
	 * @param bool $suffixed Whether the name has the suffix, which AntiSpoof has no use for.
	 */
	public function protectName( User $user, bool $suffixed ): bool {
		if ( $this->centralAuth !== null ) {
			return $this->centralAuth->registerStub( $user, !$suffixed );
		}

		if ( !$suffixed && $this->extensionRegistry->isLoaded( 'AntiSpoof' ) ) {
			new SpoofUser( $user->getName() )->record();
		}

		return true;
	}
}
