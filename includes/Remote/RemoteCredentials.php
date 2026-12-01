<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use SensitiveParameter;
use function trim;

/** The login to use on the wiki that is imported, which should be a bot password. */
final readonly class RemoteCredentials {

	public function __construct(
		public string $username,
		#[SensitiveParameter]
		public string $password,
	) {
	}

	/** @return ?self The login that was filled in, or null if nothing was, which means to read without one. */
	public static function fromInput( string $username, #[SensitiveParameter] string $password ): ?self {
		$username = trim( $username );
		if ( $username === '' && $password === '' ) {
			return null;
		}

		return new self( $username, $password );
	}

	/** @return array{username: string} Leaves the password out of dumps. */
	public function __debugInfo(): array {
		return [ 'username' => $this->username ];
	}
}
