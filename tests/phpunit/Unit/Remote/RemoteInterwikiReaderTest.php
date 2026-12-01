<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteInterwiki;
use Miraheze\RequestImport\Remote\RemoteInterwikiReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use function json_encode;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteInterwiki
 * @covers \Miraheze\RequestImport\Remote\RemoteInterwikiReader
 */
class RemoteInterwikiReaderTest extends MediaWikiUnitTestCase {

	public function testPrefixesThatAreNotLocalAreRead(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/w/api.php?action=query&format=json&formatversion=2&meta=siteinfo&siprop=interwikimap'
				. '&sifilteriw=%21local' => json_encode( [
					'query' => [ 'interwikimap' => [
						[ 'prefix' => 'wikipedia', 'url' => 'https://en.wikipedia.org/wiki/$1' ],
						[
							'prefix' => 'api',
							'url' => 'https://a.example/wiki/$1',
							'api' => 'https://a.example/api.php',
						],
						[ 'url' => 'https://no-prefix.example/$1' ],
					] ],
				] ),
		] );

		$result = new RemoteInterwikiReader( new RemoteWikiClient( $fetcher ) )
			->read( $fetcher, 'https://example.org/w/api.php' );

		$this->assertCount( 2, $result['interwikis'] );
		$this->assertSame( 1, $result['skipped'] );
		$this->assertInstanceOf( RemoteInterwiki::class, $result['interwikis'][0] );
		$this->assertSame( '', $result['interwikis'][0]->api );
		$this->assertSame( 'https://a.example/api.php', $result['interwikis'][1]->api );
	}
}
