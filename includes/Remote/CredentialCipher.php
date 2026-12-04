<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use LogicException;
use MediaWiki\Config\ServiceOptions;
use Miraheze\RequestImport\ConfigNames;
use SensitiveParameter;
use function base64_decode;
use function base64_encode;
use function hash_hkdf;
use function random_bytes;
use function sodium_crypto_aead_xchacha20poly1305_ietf_decrypt;
use function sodium_crypto_aead_xchacha20poly1305_ietf_encrypt;
use function strlen;
use function substr;
use const SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES;
use const SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;

/**
 * Encrypts the passwords of requests, so that a copy of the database does not give them away.
 * Each one is tied to its request and login, so that it cannot be moved to another row.
 */
class CredentialCipher {

	private const string KEY_CONTEXT = 'requestimport-credentials';

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::RemoteCredentialSecret,
	];

	public function __construct( private readonly ServiceOptions $options ) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/** Whether a secret is set, which is needed to store a login. */
	public function isConfigured(): bool {
		return $this->getSecret() !== '';
	}

	/** @return string Text that is safe to keep in any kind of database column. */
	public function encrypt(
		int $requestId,
		string $username,
		#[SensitiveParameter]
		string $password
	): string {
		$nonce = random_bytes( SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES );
		$encrypted = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt(
			$password,
			$this->getAssociatedData( $requestId, $username ),
			$nonce,
			$this->getKey()
		);

		return base64_encode( $nonce . $encrypted );
	}

	/** @return ?string The password, or null if it was changed, belongs to another login or the secret differs. */
	public function decrypt( int $requestId, string $username, string $stored ): ?string {
		$raw = base64_decode( $stored, true );
		if ( $raw === false || strlen( $raw ) <= SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ) {
			return null;
		}

		$password = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
			substr( $raw, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ),
			$this->getAssociatedData( $requestId, $username ),
			substr( $raw, 0, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES ),
			$this->getKey()
		);

		return $password === false ? null : $password;
	}

	private function getAssociatedData( int $requestId, string $username ): string {
		return "$requestId\n$username";
	}

	private function getSecret(): string {
		return (string)$this->options->get( ConfigNames::RemoteCredentialSecret );
	}

	private function getKey(): string {
		if ( !$this->isConfigured() ) {
			throw new LogicException( 'No secret is set to encrypt logins with.' );
		}

		return hash_hkdf(
			'sha256',
			$this->getSecret(),
			SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES,
			self::KEY_CONTEXT
		);
	}
}
