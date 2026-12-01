<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use LogicException;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\CredentialCipher;
use function base64_decode;
use function base64_encode;
use function strlen;
use function strtoupper;

/**
 * @covers \Miraheze\RequestImport\Remote\CredentialCipher
 */
class CredentialCipherTest extends MediaWikiUnitTestCase {

	private const SECRET = 'a long and random secret for the tests';

	public function testPasswordIsReadBack(): void {
		$cipher = new CredentialCipher( self::SECRET );

		$stored = $cipher->encrypt( 5, 'Name@Import', 'hunter2' );

		$this->assertStringNotContainsString( 'hunter2', $stored );
		$this->assertSame( 'hunter2', $cipher->decrypt( 5, 'Name@Import', $stored ) );
	}

	public function testSamePasswordIsStoredDifferentlyEachTime(): void {
		$cipher = new CredentialCipher( self::SECRET );

		$this->assertNotSame(
			$cipher->encrypt( 5, 'Name@Import', 'hunter2' ),
			$cipher->encrypt( 5, 'Name@Import', 'hunter2' )
		);
	}

	public function testPasswordCannotBeMovedToAnotherRequestOrName(): void {
		$cipher = new CredentialCipher( self::SECRET );
		$stored = $cipher->encrypt( 5, 'Name@Import', 'hunter2' );

		$this->assertNull( $cipher->decrypt( 6, 'Name@Import', $stored ) );
		$this->assertNull( $cipher->decrypt( 5, 'Other@Import', $stored ) );
	}

	public function testAnotherSecretCannotReadIt(): void {
		$stored = new CredentialCipher( self::SECRET )->encrypt( 5, 'Name@Import', 'hunter2' );

		$this->assertNull( new CredentialCipher( 'another secret' )->decrypt( 5, 'Name@Import', $stored ) );
	}

	public function testChangedOrBrokenTextIsNotRead(): void {
		$cipher = new CredentialCipher( self::SECRET );
		$raw = base64_decode( $cipher->encrypt( 5, 'Name@Import', 'hunter2' ), true );
		$raw[strlen( $raw ) - 1] = $raw[strlen( $raw ) - 1] ^ "\x01";

		$this->assertNull( $cipher->decrypt( 5, 'Name@Import', base64_encode( $raw ) ) );
		$this->assertNull( $cipher->decrypt( 5, 'Name@Import', 'not base64 !' ) );
		$this->assertNull( $cipher->decrypt( 5, 'Name@Import', '' ) );
		$this->assertNull( $cipher->decrypt( 5, 'Name@Import', strtoupper( 'short' ) ) );
	}

	public function testWithoutASecretNothingIsEncrypted(): void {
		$cipher = new CredentialCipher( '' );

		$this->assertFalse( $cipher->isConfigured() );
		$this->expectException( LogicException::class );
		$cipher->encrypt( 5, 'Name@Import', 'hunter2' );
	}
}
