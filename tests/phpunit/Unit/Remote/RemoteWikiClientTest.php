<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteCredentials;
use Miraheze\RequestImport\Remote\RemotePlatform;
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
			new RemoteWikiClient( $fetcher )->connect( $url, null );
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

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://example.org/w/api.php?action=help', null );

		$this->assertSame( 'https://example.org/w/api.php', $info->apiUrl );
		$this->assertSame( 'Example', $info->siteName );
		$this->assertSame( 50, $info->revisions );
		$this->assertCount( 1, $fetcher->requested );
		$this->assertStringContainsString( 'formatversion=2', $fetcher->requested[0] );
		$this->assertStringContainsString( 'meta=siteinfo', $fetcher->requested[0] );
		$this->assertStringNotContainsString( 'action=help', $fetcher->requested[0] );
	}

	public function testApiOfAServiceThatHostsWikisIsTriedWithoutReadingThePage(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://terraria.fandom.com/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://terraria.fandom.com/wiki/Main_Page', null );

		$this->assertSame( 'https://terraria.fandom.com/api.php', $info->apiUrl );
		$this->assertCount( 1, $fetcher->requested );
		$this->assertStringStartsWith( 'https://terraria.fandom.com/api.php?', $fetcher->requested[0] );
	}

	/** @dataProvider provideAdvertisedLinks */
	public function testApiThatThePageAdvertisesIsUsed( string $link ): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/wiki/Main_Page' => "<html><head><title>x</title>$link</head></html>",
			'https://example.org/custom/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://example.org/wiki/Main_Page', null );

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

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://example.org/wiki/Main_Page', null );

		$this->assertSame( 'https://example.org/w/api.php', $info->apiUrl );
	}

	public function testCandidatesAfterTheFirstAreTriedWhenOneIsNotAnApi(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/w/api.php?' => '<html>not an api</html>',
			'https://example.org/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		$info = new RemoteWikiClient( $fetcher )->connect( 'https://example.org/', null );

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
		$fetcher = new FakeRemoteFetcher( [ 'https://example.org/api.php?' => 'oops' ] );
		$client = new RemoteWikiClient( $fetcher );

		try {
			$client->query( $fetcher, 'https://example.org/api.php', [ 'meta' => 'siteinfo' ] );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::BadResponse, $e->kind );
			return;
		}

		$this->fail( 'The answer was accepted' );
	}

	public function testQueryRefusesApiErrors(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/api.php?' => json_encode( [ 'error' => [ 'code' => 'badvalue' ] ] ),
		] );
		$client = new RemoteWikiClient( $fetcher );

		try {
			$client->query( $fetcher, 'https://example.org/api.php', [ 'meta' => 'siteinfo' ] );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::BadResponse, $e->kind );
			return;
		}

		$this->fail( 'The error was accepted' );
	}

	public function testQueryNamesWhatTheWikiRefused(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/api.php?' => json_encode( [ 'error' => [ 'code' => 'permissiondenied' ] ] ),
		] );
		$client = new RemoteWikiClient( $fetcher );

		try {
			$client->query( $fetcher, 'https://example.org/api.php', [ 'list' => 'alldeletedrevisions' ] );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::PermissionDenied, $e->kind );
			$this->assertSame(
				'https://example.org/api.php answered with the error permissiondenied for alldeletedrevisions',
				$e->getMessage()
			);
			return;
		}

		$this->fail( 'The error was accepted' );
	}

	private const string TOKENS = 'https://example.org/w/api.php?action=query&format=json&formatversion=2'
		. '&meta=tokens&type=login';

	/** @return array<string, string> */
	private function loginResponses( string $result ): array {
		return [
			self::TOKENS => json_encode( [ 'query' => [ 'tokens' => [ 'logintoken' => 'abc+\\' ] ] ] ),
			'POST https://example.org/w/api.php' => json_encode( [ 'login' => [ 'result' => $result ] ] ),
			'https://example.org/w/api.php?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		];
	}

	public function testWikiIsReadLoggedInWhenALoginIsGiven(): void {
		$fetcher = new FakeRemoteFetcher( $this->loginResponses( 'Success' ) );

		$info = new RemoteWikiClient( $fetcher )->connect(
			'https://example.org/w/api.php',
			new RemoteCredentials( 'Name@Import', 'hunter2' )
		);

		$this->assertSame( 'Example', $info->siteName );
		$this->assertSame( 1, $fetcher->sessions );
		$this->assertCount( 1, $fetcher->posted );
		$this->assertSame( 'https://example.org/w/api.php', $fetcher->posted[0]['url'] );
		$this->assertSame( 'login', $fetcher->posted[0]['fields']['action'] );
		$this->assertSame( 'Name@Import', $fetcher->posted[0]['fields']['lgname'] );
		$this->assertSame( 'hunter2', $fetcher->posted[0]['fields']['lgpassword'] );
		$this->assertSame( 'abc+\\', $fetcher->posted[0]['fields']['lgtoken'] );
	}

	public function testNothingIsPostedWithoutALogin(): void {
		$fetcher = new FakeRemoteFetcher( $this->loginResponses( 'Success' ) );

		new RemoteWikiClient( $fetcher )->connect( 'https://example.org/w/api.php', null );

		$this->assertSame( 0, $fetcher->sessions );
		$this->assertSame( [], $fetcher->posted );
	}

	public function testRefusedLoginIsReported(): void {
		$fetcher = new FakeRemoteFetcher( $this->loginResponses( 'Failed' ) );

		try {
			new RemoteWikiClient( $fetcher )->connect(
				'https://example.org/w/api.php',
				new RemoteCredentials( 'Name@Import', 'wrong' )
			);
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::LoginFailed, $e->kind );
			return;
		}

		$this->fail( 'The login was accepted' );
	}

	private const string FANDOM_API = 'https://terraria.fandom.com/api.php';

	private const string FANDOM_USER = self::FANDOM_API . '?action=query&format=json&formatversion=2&meta=userinfo';

	/** @return array<string, string|RemoteWikiException> */
	private function fandomResponses( string|RemoteWikiException $login, string $user ): array {
		return [
			'POST ' . RemotePlatform::FANDOM_LOGIN_URL => $login,
			self::FANDOM_USER => $user,
			self::FANDOM_API . '?' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		];
	}

	public function testFandomIsLoggedInToWithItsOwnLogin(): void {
		$fetcher = new FakeRemoteFetcher( $this->fandomResponses(
			'{}',
			json_encode( [ 'query' => [ 'userinfo' => [ 'id' => 5, 'name' => 'Name' ] ] ] )
		) );

		$info = new RemoteWikiClient( $fetcher )->connect(
			self::FANDOM_API,
			new RemoteCredentials( 'Name', 'hunter2' )
		);

		$this->assertSame( 'Example', $info->siteName );
		$this->assertSame( 1, $fetcher->sessions );
		$this->assertCount( 1, $fetcher->posted );
		$this->assertSame( RemotePlatform::FANDOM_LOGIN_URL, $fetcher->posted[0]['url'] );
		$this->assertSame( [ 'username' => 'Name', 'password' => 'hunter2' ], $fetcher->posted[0]['fields'] );
	}

	public function testFandomThatRefusesTheLoginIsReported(): void {
		$fetcher = new FakeRemoteFetcher( $this->fandomResponses(
			new RemoteWikiException( PreflightProblemKind::Unreachable, 'answered with 401' ),
			'{}'
		) );

		try {
			new RemoteWikiClient( $fetcher )->openSession(
				self::FANDOM_API,
				new RemoteCredentials( 'Name', 'wrong' )
			);
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::LoginFailed, $e->kind );
			return;
		}

		$this->fail( 'The login was accepted' );
	}

	public function testFandomThatIsBusyIsNotTakenToHaveRefusedTheLogin(): void {
		$busy = new RemoteWikiException( PreflightProblemKind::RateLimited, 'answered with 429', transient: true );
		$fetcher = new FakeRemoteFetcher( $this->fandomResponses( $busy, '{}' ) );

		try {
			new RemoteWikiClient( $fetcher )->openSession(
				self::FANDOM_API,
				new RemoteCredentials( 'Name', 'hunter2' )
			);
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::RateLimited, $e->kind );
			return;
		}

		$this->fail( 'The login was taken to be refused' );
	}

	public function testWikiThatDoesNotSeeTheLoginIsReported(): void {
		$fetcher = new FakeRemoteFetcher( $this->fandomResponses(
			'{}',
			json_encode( [ 'query' => [ 'userinfo' => [ 'id' => 0, 'name' => '127.0.0.1', 'anon' => true ] ] ] )
		) );

		try {
			new RemoteWikiClient( $fetcher )->openSession(
				self::FANDOM_API,
				new RemoteCredentials( 'Name', 'hunter2' )
			);
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::LoginFailed, $e->kind );
			return;
		}

		$this->fail( 'The login was taken to be seen' );
	}

	public function testLoginIsNotUsedOnAnotherAddressThanTheOneGiven(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/wiki/Main_Page' => '<link rel="EditURI" type="application/rsd+xml" '
				. 'href="https://other.example.net/w/api.php?action=rsd">',
			'https://other.example.net/' => $this->siteInfo( 'MediaWiki 1.43.0' ),
		] );

		try {
			new RemoteWikiClient( $fetcher )->connect(
				'https://example.org/wiki/Main_Page',
				new RemoteCredentials( 'Name@Import', 'hunter2' )
			);
		} catch ( RemoteWikiException ) {
			// The wiki is not found on its own host, which is the point.
		}

		$this->assertSame( [], $fetcher->posted );
		foreach ( $fetcher->requested as $url ) {
			$this->assertStringNotContainsString( 'other.example.net/w/api.php?action=query', $url );
		}
	}

	public function testLoginWithoutHttpsIsRefusedBeforeItIsSent(): void {
		$fetcher = new FakeRemoteFetcher( [
			'http://example.org/w/api.php?action=query&format=json&formatversion=2&meta=tokens&type=login' =>
				json_encode( [ 'query' => [ 'tokens' => [ 'logintoken' => 'abc' ] ] ] ),
		] );

		try {
			new RemoteWikiClient( $fetcher )->connect(
				'http://example.org/w/api.php',
				new RemoteCredentials( 'Name@Import', 'hunter2' )
			);
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::LoginInsecure, $e->kind );
			$this->assertSame( [], $fetcher->posted );
			return;
		}

		$this->fail( 'The login was sent' );
	}
}
