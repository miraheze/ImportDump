<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteUrlGuard;
use Miraheze\RequestImport\Remote\RemoteWikiException;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteUrlGuard
 */
class RemoteUrlGuardTest extends MediaWikiUnitTestCase {

	private function newGuard(): RemoteUrlGuard {
		return new RemoteUrlGuard( new FakeHostResolver( [
			'example.org' => [ '93.184.216.34' ],
			'ipv6.example.org' => [ '2606:2800:220:1:248:1893:25c8:1946' ],
			'internal.example.org' => [ '10.1.2.3' ],
			'mixed.example.org' => [ '93.184.216.34', '192.168.0.10' ],
		] ), false );
	}

	private function assertRefused( PreflightProblemKind $kind, string $url ): void {
		try {
			$this->newGuard()->assertSafe( $url );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( $kind, $e->kind, $url );
			return;
		}

		$this->fail( "$url was not refused" );
	}

	/** @dataProvider provideSafeUrls */
	public function testPublicAddressesAreAccepted( string $url ): void {
		$this->newGuard()->assertSafe( $url );
		$this->addToAssertionCount( 1 );
	}

	public static function provideSafeUrls(): array {
		return [
			'https name' => [ 'https://example.org/w/api.php' ],
			'http name' => [ 'http://example.org/' ],
			'explicit port' => [ 'https://example.org:443/' ],
			'ipv6 name' => [ 'https://ipv6.example.org/' ],
			'public ipv4 literal' => [ 'http://93.184.216.34/' ],
			'public ipv6 literal' => [ 'http://[2606:2800:220:1:248:1893:25c8:1946]/' ],
			'trailing dot' => [ 'https://example.org./' ],
		];
	}

	/** @dataProvider provideUnsafeUrls */
	public function testAddressesInsideTheNetworkAreRefused( string $url ): void {
		$this->assertRefused( PreflightProblemKind::UnsafeHost, $url );
	}

	public static function provideUnsafeUrls(): array {
		return [
			'loopback' => [ 'http://127.0.0.1/' ],
			'loopback name' => [ 'http://127.1.2.3/' ],
			'private 10' => [ 'http://10.0.0.5/' ],
			'private 172' => [ 'http://172.16.0.1/' ],
			'private 192' => [ 'http://192.168.1.1/' ],
			'link local metadata' => [ 'http://169.254.169.254/latest/meta-data/' ],
			'carrier grade nat' => [ 'http://100.64.0.1/' ],
			'this network' => [ 'http://0.0.0.0/' ],
			'ipv6 loopback' => [ 'http://[::1]/' ],
			'ipv6 link local' => [ 'http://[fe80::1]/' ],
			'ipv6 unique local' => [ 'http://[fd00::1]/' ],
			'name to a private address' => [ 'http://internal.example.org/' ],
			'name with one private address' => [ 'http://mixed.example.org/' ],
			'other port' => [ 'http://example.org:8080/' ],
			'ssh port' => [ 'http://example.org:22/' ],
		];
	}

	/** @dataProvider provideInvalidUrls */
	public function testAddressesThatAreNotWebAddressesAreRefused( string $url ): void {
		$this->assertRefused( PreflightProblemKind::InvalidUrl, $url );
	}

	public static function provideInvalidUrls(): array {
		return [
			'no scheme' => [ 'example.org/w/api.php' ],
			'ftp' => [ 'ftp://example.org/' ],
			'file' => [ 'file:///etc/passwd' ],
			'gopher' => [ 'gopher://example.org/' ],
			'login in the address' => [ 'https://user:secret@example.org/' ],
			'ipv4 mapped literal' => [ 'http://[::ffff:127.0.0.1]/' ],
			'empty' => [ '' ],
		];
	}

	public function testNameThatDoesNotResolveIsUnreachable(): void {
		$this->assertRefused( PreflightProblemKind::Unreachable, 'https://missing.example.org/' );
	}

	public function testNameThatCannotBeLookedUpIsRefusedWithoutAProxy(): void {
		$this->assertRefused( PreflightProblemKind::Unreachable, 'https://unknown.example.org/' );
	}

	/** @dataProvider provideNamesForAProxy */
	public function testProxyLooksUpNamesThatThisServerCannot( string $url, bool $accepted ): void {
		$guard = new RemoteUrlGuard( new FakeHostResolver( [ 'known.example.org' => [ '10.1.2.3' ] ] ), true );

		if ( $accepted ) {
			$guard->assertSafe( $url );
			$this->addToAssertionCount( 1 );
			return;
		}

		$this->expectException( RemoteWikiException::class );
		$guard->assertSafe( $url );
	}

	public static function provideNamesForAProxy(): array {
		return [
			'public name' => [ 'https://unknown.example.org/w/api.php', true ],
			'name without a dot' => [ 'https://wiki/', false ],
			'localhost' => [ 'http://localhost/', false ],
			'name of a network' => [ 'https://wiki.internal/', false ],
			'name of a home network' => [ 'https://printer.local/', false ],
			'name that resolves inside the network' => [ 'https://known.example.org/', false ],
		];
	}
}
