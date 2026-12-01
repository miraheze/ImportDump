<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use LogicException;
use MediaWiki\Config\ServiceOptions;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Remote\CredentialCipher;
use function base64_decode;
use function base64_encode;
use function chr;
use function ord;
use function strtoupper;
use function substr;

/**
 * @covers \Miraheze\RequestImport\Remote\CredentialCipher
 */
class CredentialCipherTest extends MediaWikiUnitTestCase {

	private const string SECRET = 'a long and random secret for the tests';

	private function newCipher( string $secret ): CredentialCipher {
		return new CredentialCipher( new ServiceOptions(
			CredentialCipher::CONSTRUCTOR_OPTIONS,
			[ ConfigNames::RemoteCredentialSecret => $secret ]
		) );
	}

	public function testPasswordIsReadBack(): void {
		$cipher = $this->newCipher( self::SECRET );

		$stored = $cipher->encrypt( 5, 'Name@Import', 'hunter2' );

		$this->assertStringNotContainsString( 'hunter2', $stored );
		$this->assertSame( 'hunter2', $cipher->decrypt( 5, 'Name@Import', $stored ) );
	}

	public function testSamePasswordIsStoredDifferentlyEachTime(): void {
		$cipher = $this->newCipher( self::SECRET );

		$this->assertNotSame(
			$cipher->encrypt( 5, 'Name@Import', 'hunter2' ),
			$cipher->encrypt( 5, 'Name@Import', 'hunter2' )
		);
	}

	public function testPasswordCannotBeMovedToAnotherRequestOrName(): void {
		$cipher = $this->newCipher( self::SECRET );
		$stored = $cipher->encrypt( 5, 'Name@Import', 'hunter2' );

		$this->assertNull( $cipher->decrypt( 6, 'Name@Import', $stored ) );
		$this->assertNull( $cipher->decrypt( 5, 'Other@Import', $stored ) );
	}

	public function testAnotherSecretCannotReadIt(): void {
		$stored = $this->newCipher( self::SECRET )->encrypt( 5, 'Name@Import', 'hunter2' );

		$this->assertNull( $this->newCipher( 'another secret' )->decrypt( 5, 'Name@Import', $stored ) );
	}

	public function testChangedOrBrokenTextIsNotRead(): void {
		$cipher = $this->newCipher( self::SECRET );
		$raw = (string)base64_decode( $cipher->encrypt( 5, 'Name@Import', 'hunter2' ), true );
		$raw = substr( $raw, 0, -1 ) . chr( ord( substr( $raw, -1 ) ) ^ 1 );

		$this->assertNull( $cipher->decrypt( 5, 'Name@Import', base64_encode( $raw ) ) );
		$this->assertNull( $cipher->decrypt( 5, 'Name@Import', 'not base64 !' ) );
		$this->assertNull( $cipher->decrypt( 5, 'Name@Import', '' ) );
		$this->assertNull( $cipher->decrypt( 5, 'Name@Import', strtoupper( 'short' ) ) );
	}

	public function testWithoutASecretNothingIsEncrypted(): void {
		$cipher = $this->newCipher( '' );

		$this->assertFalse( $cipher->isConfigured() );
		$this->expectException( LogicException::class );
		$cipher->encrypt( 5, 'Name@Import', 'hunter2' );
	}
}
