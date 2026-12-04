<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use InvalidArgumentException;
use MediaWiki\Context\RequestContext;
use MediaWiki\User\ExternalUserNames;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserRigorOptions;
use function str_ends_with;

/** Finds the user on this wiki for a user of the wiki that is imported. */
class RemoteUserResolver {

	/** The name that is used when the wiki hides the user. */
	private const string HIDDEN_USER = 'Unknown user';

	public function __construct(
		private readonly UserFactory $userFactory,
	) {
	}

	/**
	 * A user that is not on this wiki keeps their name with the prefix of the imported wiki, and an address
	 * stays as it is.
	 */
	public function resolve( string $name, ExternalUserNames $userNames ): User {
		$name = $userNames->applyPrefix( $name !== '' ? $name : self::HIDDEN_USER );

		$user = $this->userFactory->newFromName( $name );
		if ( $user === null && str_ends_with( $name, RemoteUserImporter::CONFLICT_SUFFIX ) ) {
			// The account of a name that a user here has, which cannot pass the check of a name.
			$user = $this->userFactory->newFromName( $name, UserRigorOptions::RIGOR_NONE );
		}

		$userId = $user ? $user->getId() : 0;
		$userText = $user ? $user->getName() : $name;

		try {
			return $this->userFactory->newFromAnyId( $userId, $userText );
		} catch ( InvalidArgumentException ) {
			return RequestContext::getMain()->getUser();
		}
	}
}
