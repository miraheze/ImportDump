<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteUrl;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteUrl
 */
class RemoteUrlTest extends MediaWikiUnitTestCase {

	/** @dataProvider provideOrigins */
	public function testGetOrigin( string $url, ?string $expected ): void {
		$this->assertSame( $expected, RemoteUrl::getOrigin( $url ) );
	}

	public static function provideOrigins(): array {
		return [
			'with a path' => [ 'https://example.org/wiki/Main_Page?x=1', 'https://example.org' ],
			'with a port' => [ 'http://example.org:80/w/', 'http://example.org:80' ],
			'without a scheme' => [ 'example.org/wiki', null ],
		];
	}

	/** @dataProvider provideReferences */
	public function testResolve( string $reference, ?string $expected ): void {
		$this->assertSame( $expected, RemoteUrl::resolve( 'https://example.org/wiki/Main_Page', $reference ) );
	}

	public static function provideReferences(): array {
		return [
			'full address' => [ 'http://other.example/w/api.php', 'http://other.example/w/api.php' ],
			'same scheme' => [ '//cdn.example/w/api.php', 'https://cdn.example/w/api.php' ],
			'from the root' => [ '/w/api.php', 'https://example.org/w/api.php' ],
			'relative path' => [ 'api.php', null ],
		];
	}
}
