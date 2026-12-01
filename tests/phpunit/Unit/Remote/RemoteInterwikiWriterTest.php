<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWiki\Interwiki\InterwikiLookup;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteInterwiki;
use Miraheze\RequestImport\Remote\RemoteInterwikiWriter;
use Wikimedia\Rdbms\IConnectionProvider;
use function str_repeat;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteInterwikiWriter
 */
class RemoteInterwikiWriterTest extends MediaWikiUnitTestCase {

	private function newWriter( IConnectionProvider $provider ): RemoteInterwikiWriter {
		return new RemoteInterwikiWriter( $provider, $this->createMock( InterwikiLookup::class ) );
	}

	/** @dataProvider provideInterwikis */
	public function testPrefixIsOnlyValidWhenItsNameAndAddressAreWhatTheWikiAllows(
		string $prefix,
		string $url,
		bool $expected
	): void {
		$writer = $this->newWriter( $this->createMock( IConnectionProvider::class ) );

		$this->assertSame( $expected, $writer->isValid( new RemoteInterwiki( $prefix, $url, '', false ) ) );
	}

	/** @return array<string, array{string, string, bool}> */
	public static function provideInterwikis(): array {
		return [
			'an ordinary prefix' => [ 'wikipedia', 'https://en.wikipedia.org/wiki/$1', true ],
			'a prefix in capitals' => [ 'WikiPedia', 'https://en.wikipedia.org/wiki/$1', true ],
			'a prefix with a dot, a dash and an underscore' => [ 'a.b-c_d', 'https://a.example.org/$1', true ],
			'an address without a scheme' => [ 'other', '//other.example.org/wiki/$1', true ],
			'an address that is not secure' => [ 'other', 'http://other.example.org/wiki/$1', true ],
			'the longest prefix' => [ str_repeat( 'a', 32 ), 'https://a.example.org/$1', true ],
			'a prefix that is too long' => [ str_repeat( 'a', 33 ), 'https://a.example.org/$1', false ],
			'a prefix that starts with a dash' => [ '-a', 'https://a.example.org/$1', false ],
			'a prefix with a space' => [ 'a b', 'https://a.example.org/$1', false ],
			'a prefix with a colon' => [ 'a:b', 'https://a.example.org/$1', false ],
			'no prefix' => [ '', 'https://a.example.org/$1', false ],
			'an address with no place for the title' => [ 'other', 'https://other.example.org/wiki/', false ],
			'an address that is not a web address' => [ 'other', 'javascript:alert($1)', false ],
			'an address that is too long' => [
				'other',
				'https://a.example.org/' . str_repeat( 'a', 1000 ) . '$1',
				false,
			],
		];
	}

	public function testPrefixThatIsNotValidIsNotWritten(): void {
		$provider = $this->createMock( IConnectionProvider::class );
		$provider->expects( $this->never() )->method( 'getPrimaryDatabase' );

		$written = $this->newWriter( $provider )->write(
			new RemoteInterwiki( 'not valid', 'https://a.example.org/$1', '', false )
		);

		$this->assertFalse( $written );
	}
}
