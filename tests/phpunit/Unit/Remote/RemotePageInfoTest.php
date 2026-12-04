<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemotePageInfo;
use Miraheze\RequestImport\Remote\RemotePageReader;
use Miraheze\RequestImport\Remote\RemoteProtection;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use function array_keys;
use function http_build_query;
use function json_encode;

/**
 * @covers \Miraheze\RequestImport\Remote\RemotePageInfo
 * @covers \Miraheze\RequestImport\Remote\RemotePageReader
 * @covers \Miraheze\RequestImport\Remote\RemoteProtection
 */
class RemotePageInfoTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	public function testPageThatExistsHasItsIdAndWhatRestrictsIt(): void {
		$info = RemotePageInfo::newFromApi( [
			'pageid' => 5,
			'ns' => 0,
			'title' => 'A page',
			'protection' => [ [ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity' ] ],
		] );

		$this->assertNotNull( $info );
		$this->assertTrue( $info->exists );
		$this->assertSame( 5, $info->pageId );
		$protection = $info->protection;
		$this->assertNotNull( $protection );
		$this->assertTrue( $protection->exists );
		$this->assertSame( 'sysop', $protection->restrictions['edit']['level'] );
	}

	public function testPageThatExistsWithoutRestrictionsHasNone(): void {
		$info = RemotePageInfo::newFromApi( [ 'pageid' => 5, 'ns' => 0, 'title' => 'A page', 'protection' => [] ] );

		$this->assertNotNull( $info );
		$this->assertNull( $info->protection );
	}

	public function testMissingTitleKeepsWhatStopsItFromBeingCreated(): void {
		$info = RemotePageInfo::newFromApi( [
			'ns' => 0,
			'title' => 'A page',
			'missing' => true,
			'protection' => [ [ 'type' => 'create', 'level' => 'sysop', 'expiry' => 'infinity' ] ],
		] );

		$this->assertNotNull( $info );
		$this->assertFalse( $info->exists );
		$protection = $info->protection;
		$this->assertNotNull( $protection );
		$this->assertFalse( $protection->exists );
		$this->assertSame( [ 'create' ], array_keys( $protection->restrictions ) );
	}

	public function testMissingPageIdIsKnownWithoutATitle(): void {
		$info = RemotePageInfo::newFromApi( [ 'pageid' => 9, 'missing' => true ] );

		$this->assertNotNull( $info );
		$this->assertFalse( $info->exists );
		$this->assertNull( $info->protection );
	}

	public function testInvalidTitleIsNotAPage(): void {
		$this->assertNull( RemotePageInfo::newFromApi( [ 'title' => '<>', 'invalid' => true ] ) );
	}

	public function testMissingPageOnlyKeepsACreateRestriction(): void {
		$this->assertNull( RemoteProtection::newFromMissingPage( [
			'ns' => 0,
			'title' => 'A page',
			'protection' => [ [ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity' ] ],
		] ) );
	}

	public function testReaderAsksByTitleAndById(): void {
		$byTitle = self::API . '?' . http_build_query( [
			'action' => 'query',
			'format' => 'json',
			'formatversion' => 2,
			'titles' => 'A page',
			'prop' => 'info',
			'inprop' => 'protection',
		] );
		$byId = self::API . '?' . http_build_query( [
			'action' => 'query',
			'format' => 'json',
			'formatversion' => 2,
			'pageids' => 5,
			'prop' => 'info',
			'inprop' => 'protection',
		] );
		$fetcher = new FakeRemoteFetcher( [
			$byTitle => json_encode( [ 'query' => [ 'pages' => [
				[ 'pageid' => 5, 'ns' => 0, 'title' => 'A page' ],
			] ] ] ),
			$byId => json_encode( [ 'query' => [ 'pages' => [ [ 'pageid' => 5, 'missing' => true ] ] ] ] ),
		] );
		$reader = new RemotePageReader( new RemoteWikiClient( $fetcher ) );

		$found = $reader->findByTitle( $fetcher, self::API, 'A page' );
		$this->assertNotNull( $found );
		$this->assertTrue( $found->exists );

		$missing = $reader->findById( $fetcher, self::API, 5 );
		$this->assertNotNull( $missing );
		$this->assertFalse( $missing->exists );
	}
}
