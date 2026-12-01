<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use function json_encode;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteWikiClient
 */
class RemoteWikiClientTest extends MediaWikiUnitTestCase {

	private function siteInfo( string $generator ): string {
		return json_encode( [
			'batchcomplete' => true,
			'query' => [
				'general' => [ 'sitename' => 'Example', 'generator' => $generator, 'lang' => 'en' ],
				'statistics' => [ 'pages' => 10, 'edits' => 50, 'images' => 2 ],
			],
		] );
	}

	private function assertFails( PreflightProblemKind $kind, FakeRemoteFetcher $fetcher, string $url ): void {
		try {
			new RemoteWikiClient( $fetcher )->connect( $url );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( $kind, $e->kind );
			return;
		}

		$this->fail( 'The wiki was read' );
	}

	public function testApiAddressIsReadDirectly(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/w/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://example.org/w/api.php?action=help' );

		$this->assertSame( 'https://example.org/w/api.php', $info->apiUrl );
		$this->assertSame( 'Example', $info->siteName );
		$this->assertSame( 50, $info->revisions );
		$this->assertCount( 1, $fetcher->requested );
		$this->assertStringContainsString( 'formatversion=2', $fetcher->requested[0] );
		$this->assertStringContainsString( 'meta=siteinfo', $fetcher->requested[0] );
		$this->assertStringNotContainsString( 'action=help', $fetcher->requested[0] );
	}

	/** @dataProvider provideAdvertisedLinks */
	public function testApiThatThePageAdvertisesIsUsed( string $link ): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/wiki/Main_Page' => "<html><head><title>x</title>$link</head></html>",
			'https://example.org/custom/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://example.org/wiki/Main_Page' );

		$this->assertSame( 'https://example.org/custom/api.php', $info->apiUrl );
	}

	public static function provideAdvertisedLinks(): array {
		return [
			'protocol relative' => [
				'<link rel="EditURI" type="application/rsd+xml" href="//example.org/custom/api.php?action=rsd">',
			],
			'from the root' => [
				'<link rel="EditURI" type="application/rsd+xml" href="/custom/api.php?action=rsd" />',
			],
			'href first' => [ '<link href="https://example.org/custom/api.php?action=rsd" rel="EditURI">' ],
		];
	}

	public function testCommonPathIsTriedWhenThePageAdvertisesNothing(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/wiki/Main_Page' => '<html><head></head></html>',
			'https://example.org/w/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://example.org/wiki/Main_Page' );

		$this->assertSame( 'https://example.org/w/api.php', $info->apiUrl );
	}

	public function testCandidatesAfterTheFirstAreTriedWhenOneIsNotAnApi(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/w/api.php?' => '<html>not an api</html>',
			'https://example.org/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://example.org/' );

		$this->assertSame( 'https://example.org/api.php', $info->apiUrl );
	}

	public function testPrivateWikiStopsTheSearch(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/w/api.php?' => json_encode( [ 'error' => [ 'code' => 'readapidenied' ] ] ),
			'https://example.org/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		$this->assertFails( PreflightProblemKind::PrivateWiki, $fetcher, 'https://example.org/' );
		$this->assertCount( 2, $fetcher->requested );
	}

	public function testRefusedAddressStopsTheSearch(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/' => new RemoteWikiException( PreflightProblemKind::UnsafeHost, 'No' ),
		] );

		$this->assertFails( PreflightProblemKind::UnsafeHost, $fetcher, 'https://example.org/' );
		$this->assertCount( 1, $fetcher->requested );
	}

	public function testRateLimitStopsTheSearch(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/w/api.php?' => new RemoteWikiException( PreflightProblemKind::RateLimited, 'Slow' ),
		] );

		$this->assertFails( PreflightProblemKind::RateLimited, $fetcher, 'https://example.org/w/api.php' );
	}

	public function testOtherSoftwareIsNotFound(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/wiki/Main_Page' => '<html></html>',
			'https://example.org/w/api.php?' => $this->siteInfo( 'Wiki.js 2.5' ),
			'https://example.org/api.php?' => $this->siteInfo( 'Wiki.js 2.5' ),
		] );

		$this->assertFails( PreflightProblemKind::ApiNotFound, $fetcher, 'https://example.org/wiki/Main_Page' );
	}

	public function testNothingThereIsNotFound(): void {
		$this->assertFails(
			PreflightProblemKind::Unreachable,
			new FakeRemoteFetcher( [] ),
			'https://example.org/'
		);
	}

	public function testQueryRefusesAnswersThatAreNotJson(): void {
		$client = new RemoteWikiClient( new FakeRemoteFetcher( [ 'https://example.org/api.php?' => 'oops' ] ) );

		try {
			$client->query( 'https://example.org/api.php', [ 'meta' => 'siteinfo' ] );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::BadResponse, $e->kind );
			return;
		}

		$this->fail( 'The answer was accepted' );
	}

	public function testQueryRefusesApiErrors(): void {
		$client = new RemoteWikiClient( new FakeRemoteFetcher( [
			'https://example.org/api.php?' => json_encode( [ 'error' => [ 'code' => 'badvalue' ] ] ),
		] ) );

		try {
			$client->query( 'https://example.org/api.php', [ 'meta' => 'siteinfo' ] );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::BadResponse, $e->kind );
			return;
		}

		$this->fail( 'The error was accepted' );
	}
}
