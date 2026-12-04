<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Claim;

use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\User\User;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\NormalizedException\NormalizedException;
use function array_diff;

/** What taking over an account needs of CentralAuth. This is only made when CentralAuth is loaded. */
class CentralAuthClaimer {

	/**
	 * Whether nobody has taken over the account. That is so if no global account is tied to it, or the global account
	 * that it is tied to has no password, which is how a stub is made.
	 */
	public function isUnclaimed( string $name ): bool {
		$centralUser = CentralAuthUser::getPrimaryInstanceByName( $name );
		return !$centralUser->isAttached() || $centralUser->getPassword() === '';
	}

	/**
	 * Whether the name is free for an account here. A global account that is tied to the account here does not
	 * count against it, nor does the account here, but a global account that is not tied to it does, and so does an
	 * account of another wiki that is not tied to a global account.
	 */
	public function isNameFree( string $name ): bool {
		$centralUser = CentralAuthUser::getPrimaryInstanceByName( $name );
		return ( !$centralUser->exists() || $centralUser->isAttached() ) &&
			!array_diff( $centralUser->listUnattached(), [ WikiMap::getCurrentWikiId() ] );
	}

	/**
	 * Makes a global account without a password for an account that was made for a stub, and ties them. It cannot
	 * be logged in to until the stub is taken over, and as it is tied nobody else can make a global account of the
	 * name, or log in with it on another wiki and leave the stub in the way.
	 */
	public function registerStub( User $user ): bool {
		$centralUser = CentralAuthUser::getPrimaryInstanceByName( $user->getName() );
		if ( !$centralUser->register( null, null ) ) {
			return false;
		}

		$centralUser->attach( WikiMap::getCurrentWikiId(), 'new', false );
		$centralUser->addLocalName( WikiMap::getCurrentWikiId() );

		// Without this a name that looks like the one of the stub could be made.
		CentralAuthServices::getAntiSpoofManager()->getSpoofUser( $user->getName() )->record();
		return true;
	}

	/**
	 * Gives the global account of the account a password. A stub that has a global account is tied to it already.
	 * Otherwise a global account is made and tied to it, and the accounts of the other wikis are made.
	 */
	public function register( User $user, string $password ): bool {
		$centralUser = CentralAuthUser::getPrimaryInstanceByName( $user->getName() );
		if ( $centralUser->exists() ) {
			if ( !$centralUser->isAttached() ) {
				return false;
			}

			try {
				$centralUser->setPassword( $password );
			} catch ( NormalizedException ) {
				return false;
			}
		} else {
			if ( !$centralUser->register( $password, '' ) ) {
				return false;
			}

			$centralUser->attach( WikiMap::getCurrentWikiId(), 'new' );
		}

		CentralAuthServices::getUtilityService()->scheduleCreationJobs( $centralUser );
		return true;
	}
}
