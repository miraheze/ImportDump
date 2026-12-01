<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteProtectionReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use function http_build_query;
use function iterator_to_array;
use function json_encode;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteProtectionReader
 * @covers \Miraheze\RequestImport\Remote\RemoteContinue
 */
class RemoteProtectionReaderTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	/** @param array<string, string|int> $params */
	private function getUrl( array $params ): string {
		$defaults = [ 'action' => 'query', 'format' => 'json', 'formatversion' => 2 ];
		return self::API . '?' . http_build_query( $defaults + $params );
	}

	/** @return array<string, mixed> */
	private function newPage( string $title ): array {
		return [
			'ns' => 0,
			'title' => $title,
			'protection' => [ [ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity' ] ],
		];
	}

	public function testPagesAreReadUntilNothingContinues(): void {
		$base = [
			'generator' => 'allpages',
			'gapnamespace' => 0,
			'gapprtype' => 'edit|move|upload',
			'gaplimit' => 500,
			'prop' => 'info',
			'inprop' => 'protection',
		];

		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( $base + [ 'gapcontinue' => 'B', 'continue' => 'gapcontinue||' ] ) => json_encode( [
				'query' => [ 'pages' => [ $this->newPage( 'B' ) ] ],
			] ),
			$this->getUrl( $base ) => json_encode( [
				'continue' => [ 'gapcontinue' => 'B', 'continue' => 'gapcontinue||' ],
				'query' => [ 'pages' => [ $this->newPage( 'A' ), [ 'ns' => 0, 'title' => 'Plain' ] ] ],
			] ),
		] );

		$reader = new RemoteProtectionReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->readPages( $fetcher, self::API, 0 ), false );

		$this->assertCount( 2, $batches );
		$this->assertSame( 'A', $batches[0]['protections'][0]->title );
		$this->assertSame( 1, $batches[0]['skipped'] );
		$this->assertSame( 'B', $batches[1]['protections'][0]->title );
	}

	public function testTitlesAreRead(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( [
				'list' => 'protectedtitles',
				'ptlimit' => 500,
				'ptprop' => 'timestamp|level|expiry|comment',
			] ) => json_encode( [
				'query' => [ 'protectedtitles' => [
					[ 'ns' => 0, 'title' => 'Not yet', 'level' => 'sysop', 'expiry' => 'infinity' ],
				] ],
			] ),
		] );

		$reader = new RemoteProtectionReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->readTitles( $fetcher, self::API ), false );

		$this->assertCount( 1, $batches );
		$this->assertFalse( $batches[0]['protections'][0]->exists );
	}
}
