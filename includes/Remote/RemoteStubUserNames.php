<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\User\ExternalUserNames;

/** Gives a user of the imported wiki the account that was made for them, and the others the usual name. */
class RemoteStubUserNames extends ExternalUserNames {

	/**
	 * @param string $usernamePrefix
	 * @param bool $assignKnownUsers
	 * @param array<string, string> $stubs The names of the accounts that were made, by the name on the imported wiki.
	 */
	public function __construct(
		string $usernamePrefix,
		bool $assignKnownUsers,
		private readonly array $stubs,
	) {
		parent::__construct( $usernamePrefix, $assignKnownUsers );
	}

	/** @inheritDoc */
	public function applyPrefix( $name ) {
		return $this->stubs[$name] ?? parent::applyPrefix( $name );
	}
}
