<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Claim;

use MediaWiki\Extension\CentralAuth\CentralAuthServices;
use MediaWiki\Extension\CentralAuth\User\CentralAuthUser;
use MediaWiki\User\User;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\NormalizedException\NormalizedException;
use Wikimedia\Rdbms\IDBAccessObject;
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
	 * Whether a stub can be made with the name here. That is so if the name is free, or the global account of it is
	 * left over from a stub that is gone, such as when a wiki that was deleted is imported again.
	 */
	public function canMakeStub( string $name ): bool {
		return $this->isNameFree( $name ) || $this->isLeftover( CentralAuthUser::getPrimaryInstanceByName( $name ) );
	}

	/**
	 * Whether a global account is what a stub left behind: it has no password, is not locked or hidden, and no
	 * account is tied to it. An account that is tied to a wiki could be the stub of another user of that name, so
	 * it is not taken. A record of the name here that nothing is tied to is the stub that was left, so it does not
	 * count.
	 */
	private function isLeftover( CentralAuthUser $centralUser ): bool {
		return $centralUser->exists() &&
			$centralUser->getPassword() === '' &&
			!$centralUser->isLocked() &&
			!$centralUser->isHidden() &&
			!$centralUser->queryAttachedBasic() &&
			!array_diff( $centralUser->listUnattached(), [ WikiMap::getCurrentWikiId() ] );
	}

	/**
	 * Makes a global account without a password for an account that was made for a stub, and ties them. It cannot
	 * be logged in to until the stub is taken over, and as it is tied nobody else can make a global account of the
	 * name, or log in with it on another wiki and leave the stub in the way.
	 *
	 * @param User $user
	 * @param bool $recordSpoof Whether the name is recorded for AntiSpoof, which a name with the suffix does not need
	 *  as it cannot be mistaken for the name of a user that is made the usual way.
	 */
	public function registerStub( User $user, bool $recordSpoof ): bool {
		$centralUser = CentralAuthUser::getPrimaryInstanceByName( $user->getName() );
		// A global account that a stub left behind is used again, as no other user has it.
		if ( !$this->isLeftover( $centralUser ) && !$centralUser->register( null, '' ) ) {
			return false;
		}

		$centralUser->attach( WikiMap::getCurrentWikiId(), 'new', false );
		$centralUser->addLocalName( WikiMap::getCurrentWikiId() );

		if ( $recordSpoof ) {
			// Without this a name that looks like the one of the stub could be made.
			CentralAuthServices::getAntiSpoofManager()->getSpoofUser( $user->getName() )->record();
		}

		return true;
	}

	/** Whether the account is tied to a global account, which is so for the accounts that are made for stubs. */
	public function isTied( string $name ): bool {
		$centralUser = CentralAuthUser::getPrimaryInstanceByName( $name );
		return $centralUser->exists() && $centralUser->isAttached();
	}

	/** Whether the global account is being renamed to the name, which is done by a job that takes a while. */
	public function isBeingRenamed( string $name ): bool {
		return CentralAuthUser::getPrimaryInstanceByName( $name )
			->renameInProgressOn( WikiMap::getCurrentWikiId(), IDBAccessObject::READ_LATEST ) !== false;
	}

	/**
	 * Gives the global account of a stub another name and a password. The accounts of every wiki that is tied to it
	 * are renamed by a job, as a global rename does, which leaves nothing of the old name behind and ties the account
	 * again when it is done. The accounts of the other wikis are not made, as the account is not there to be made on
	 * until the rename is done. They are made when the user visits them.
	 */
	public function renameStub( User $user, User $newUser, User $actor, string $password ): bool {
		$oldCentral = CentralAuthUser::getPrimaryInstanceByName( $user->getName() );
		if ( !$oldCentral->exists() || !$oldCentral->isAttached() || $oldCentral->renameInProgress() ) {
			return false;
		}

		$renamed = CentralAuthServices::getGlobalRenameFactory()
			->newGlobalRenameUser( $actor, $oldCentral, $newUser->getName() )
			->rename( [
				'movepages' => true,
				'suppressredirects' => false,
				'reason' => 'Name taken when the account was taken over',
			] );

		if ( !$renamed->isOK() ) {
			return false;
		}

		try {
			return CentralAuthUser::getPrimaryInstanceByName( $newUser->getName() )->setPassword( $password );
		} catch ( NormalizedException ) {
			return false;
		}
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
