<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Claim;

use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\User\User;
use MediaWiki\WikiMap\WikiMap;
use function array_diff;

/** What taking over an account needs of CentralAuth. This is only made when CentralAuth is loaded. */
class CentralAuthClaimer {

	/** Whether the account is tied to a global account already, which is then not a stub anymore. */
	public function isAttached( string $name ): bool {
		return CentralAuthUser::getPrimaryInstanceByName( $name )->isAttached();
	}

	/** Whether no global account has the name and no other wiki has an account of it that is not tied to one. */
	public function isNameFree( string $name ): bool {
		$centralUser = CentralAuthUser::getPrimaryInstanceByName( $name );
		return !$centralUser->exists() &&
			!array_diff( $centralUser->listUnattached(), [ WikiMap::getCurrentWikiId() ] );
	}

	/** Makes a global account of the name and ties the account here to it. */
	public function register( User $user, string $password ): bool {
		$centralUser = CentralAuthUser::getPrimaryInstanceByName( $user->getName() );
		if ( !$centralUser->register( $password, '' ) ) {
			return false;
		}

		$centralUser->attach( WikiMap::getCurrentWikiId(), 'new' );
		CentralAuthServices::getUtilityService()->scheduleCreationJobs( $centralUser );
		return true;
	}
}
