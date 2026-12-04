<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Http\HttpRequestFactory;
use MediaWiki\Http\MWHttpRequest;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Remote\HttpRemoteFetcher;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemotePlatform;
use Miraheze\RequestImport\Remote\RemoteUrlGuard;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use StatusValue;
use Wikimedia\CookieJar;
use function array_shift;
use function count;
use function file_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * @covers \Miraheze\RequestImport\Remote\HttpRemoteFetcher
 */
class HttpRemoteFetcherTest extends MediaWikiUnitTestCase {

	/** @var list<array{string, array<string, mixed>}> The address and options of every request that was made. */
	private array $requests = [];

	/** @var list<array<string, string>> The headers that were set on every request, in the same order. */
	private array $headers = [];

	/** The cookies that every answer has, which are the cookies of the session that asked for it. */
	private ?CookieJar $cookieJar = null;

	/** @var array<string, list<string>> The headers that every answer has. */
	private array $responseHeaders = [];

	/** @param list<array{int, string, ?string}> $answers The status, body and location of each answer in turn. */
	private function newFetcher( array $answers, int $maxSize, string $userAgent ): HttpRemoteFetcher {
		$this->requests = [];
		$this->headers = [];

		$factory = $this->createMock( HttpRequestFactory::class );
		$factory->method( 'create' )->willReturnCallback(
			function ( string $url, array $options ) use ( &$answers ): MWHttpRequest {
				$this->requests[] = [ $url, $options ];
				$index = count( $this->requests ) - 1;
				$this->headers[$index] = [];
				[ $code, $body, $location ] = array_shift( $answers );

				/**
				 * @param mixed $resource @phan-unused-param
				 * @param string $data @phan-unused-param
				 */
				$callback = static fn ( mixed $resource, string $data ): int => 0;
				$request = $this->createMock( MWHttpRequest::class );
				$request->method( 'setHeader' )->willReturnCallback(
					function ( string $name, string $value ) use ( $index ): void {
						$this->headers[$index][$name] = $value;
					}
				);

				$request->method( 'setCallback' )->willReturnCallback(
					static function ( callable $given ) use ( &$callback ): void {
						$callback = $given;
					}
				);

				$request->method( 'execute' )->willReturnCallback(
					static function () use ( &$callback, $body ): StatusValue {
						$callback( null, $body );
						return StatusValue::newGood();
					}
				);

				$request->method( 'getStatus' )->willReturn( $code );
				$request->method( 'getResponseHeader' )->willReturn( $location );
				$request->method( 'getResponseHeaders' )->willReturn( $this->responseHeaders );
				$request->method( 'getCookieJar' )->willReturn( $this->cookieJar );
				return $request;
			}
		);

		return new HttpRemoteFetcher(
			$factory,
			new RemoteUrlGuard( new FakeHostResolver( [
				'example.org' => [ '93.184.216.34' ],
				'terraria.fandom.com' => [ '93.184.216.35' ],
				'services.fandom.com' => [ '93.184.216.36' ],
				'static.wikia.nocookie.net' => [ '93.184.216.37' ],
				'internal.example.org' => [ '10.1.2.3' ],
			] ), false ),
			new ServiceOptions( HttpRemoteFetcher::CONSTRUCTOR_OPTIONS, [
				ConfigNames::RemoteMaxResponseSize => $maxSize,
				ConfigNames::RemoteTimeout => 7,
				ConfigNames::RemoteUserAgent => $userAgent,
			] ),
			false
		);
	}

	private function assertFails( PreflightProblemKind $kind, HttpRemoteFetcher $fetcher, string $url ): void {
		try {
			$fetcher->fetch( $url );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( $kind, $e->kind );
			return;
		}

		$this->fail( 'The address was fetched' );
	}

	public function testBodyIsReturned(): void {
		$fetcher = $this->newFetcher( [ [ 200, '{"ok":true}', null ] ], 1000, '' );

		$this->assertSame( '{"ok":true}', $fetcher->fetch( 'https://example.org/w/api.php' ) );
	}

	public function testRequestIsMadeWithoutFollowingRedirectsOnItsOwn(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'x', null ] ], 1000, '' );
		$fetcher->fetch( 'https://example.org/w/api.php' );

		$this->assertSame( 'https://example.org/w/api.php', $this->requests[0][0] );
		$this->assertFalse( $this->requests[0][1]['followRedirects'] );
		$this->assertSame( 7, $this->requests[0][1]['timeout'] );
		$this->assertSame( 7, $this->requests[0][1]['connectTimeout'] );
		$this->assertArrayNotHasKey( 'userAgent', $this->requests[0][1] );
	}

	public function testConfiguredUserAgentIsSent(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'x', null ] ], 1000, 'ImportBot/1.0' );
		$fetcher->fetch( 'https://example.org/w/api.php' );

		$this->assertSame( 'ImportBot/1.0', $this->requests[0][1]['userAgent'] );
	}

	public function testRedirectIsFollowedWithTheAddressChecked(): void {
		$fetcher = $this->newFetcher(
			[ [ 301, '', '/w/api.php' ], [ 200, 'moved', null ] ],
			1000,
			''
		);

		$this->assertSame( 'moved', $fetcher->fetch( 'http://example.org/api.php' ) );
		$this->assertSame( 'http://example.org/w/api.php', $this->requests[1][0] );
	}

	public function testRedirectToAnAddressInsideTheNetworkIsRefused(): void {
		$fetcher = $this->newFetcher(
			[ [ 302, '', 'http://internal.example.org/admin' ], [ 200, 'secret', null ] ],
			1000,
			''
		);

		$this->assertFails( PreflightProblemKind::UnsafeHost, $fetcher, 'https://example.org/' );
		$this->assertCount( 1, $this->requests );
	}

	public function testRedirectWithoutAWhereToIsRefused(): void {
		$fetcher = $this->newFetcher( [ [ 302, '', null ] ], 1000, '' );

		$this->assertFails( PreflightProblemKind::BadResponse, $fetcher, 'https://example.org/' );
	}

	public function testEndlessRedirectsAreStopped(): void {
		$answers = [];
		for ( $i = 0; $i < 6; $i++ ) {
			$answers[] = [ 302, '', "/loop$i" ];
		}

		$fetcher = $this->newFetcher( $answers, 1000, '' );

		$this->assertFails( PreflightProblemKind::BadResponse, $fetcher, 'https://example.org/' );
		$this->assertCount( 4, $this->requests );
	}

	public function testRefusedAddressIsNeverRequested(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'secret', null ] ], 1000, '' );

		$this->assertFails( PreflightProblemKind::UnsafeHost, $fetcher, 'http://internal.example.org/' );
		$this->assertSame( [], $this->requests );
	}

	public function testTooManyRequestsIsReported(): void {
		$fetcher = $this->newFetcher( [ [ 429, '', null ] ], 1000, '' );

		$this->assertFails( PreflightProblemKind::RateLimited, $fetcher, 'https://example.org/' );
	}

	/** @dataProvider provideTransientStatuses */
	public function testStatusesThatCanPassAreMarkedToTryAgain( int $code, bool $transient ): void {
		$fetcher = $this->newFetcher( [ [ $code, '', null ] ], 1000, '' );

		try {
			$fetcher->fetch( 'https://example.org/' );
			$this->fail( 'The address was read' );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( $transient, $e->transient );
		}
	}

	public static function provideTransientStatuses(): array {
		return [
			'no answer' => [ 0, true ],
			'bad gateway' => [ 502, true ],
			'unavailable' => [ 503, true ],
			'timeout' => [ 504, true ],
			'too many requests' => [ 429, true ],
			'forbidden' => [ 403, false ],
			'not found' => [ 404, false ],
		];
	}

	/** @dataProvider provideFailingStatuses */
	public function testErrorStatusesAreUnreachable( int $code ): void {
		$fetcher = $this->newFetcher( [ [ $code, 'error page', null ] ], 1000, '' );

		$this->assertFails( PreflightProblemKind::Unreachable, $fetcher, 'https://example.org/' );
	}

	public static function provideFailingStatuses(): array {
		return [
			'forbidden' => [ 403 ],
			'not found' => [ 404 ],
			'server error' => [ 500 ],
			'unavailable' => [ 503 ],
			'no answer' => [ 0 ],
		];
	}

	public function testAnswerThatIsTooBigIsRefused(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'more than ten bytes', null ] ], 10, '' );

		$this->assertFails( PreflightProblemKind::BadResponse, $fetcher, 'https://example.org/' );
	}

	public function testDownloadIsWrittenToTheFile(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'file contents', null ] ], 10, '' );
		$path = tempnam( sys_get_temp_dir(), 'requestimport-test' );

		try {
			$fetcher->download( 'https://example.org/a.png', $path, 100, null );
			$this->assertSame( 'file contents', file_get_contents( $path ) );
		} finally {
			unlink( $path );
		}
	}

	public function testDownloadThatIsTooBigIsRefused(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'file contents', null ] ], 1000, '' );
		$path = tempnam( sys_get_temp_dir(), 'requestimport-test' );

		try {
			$fetcher->download( 'https://example.org/a.png', $path, 5, null );
			$this->fail( 'The download was kept' );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::BadResponse, $e->kind );
		} finally {
			unlink( $path );
		}
	}

	public function testDownloadRedirectToAnAddressInsideTheNetworkIsRefused(): void {
		$fetcher = $this->newFetcher(
			[ [ 302, '', 'http://internal.example.org/a.png' ], [ 200, 'secret', null ] ],
			1000,
			''
		);
		$path = tempnam( sys_get_temp_dir(), 'requestimport-test' );

		try {
			$fetcher->download( 'https://example.org/a.png', $path, 100, null );
			$this->fail( 'The redirect was followed' );
		} catch ( RemoteWikiException ) {
			$this->assertCount( 1, $this->requests );
		} finally {
			unlink( $path );
		}
	}

	public function testPostIsSentWithItsFields(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'ok', null ] ], 1000, '' );

		$this->assertSame( 'ok', $fetcher->post( 'https://example.org/w/api.php', [ 'lgname' => 'Name' ] ) );
		$this->assertSame( 'POST', $this->requests[0][1]['method'] );
		$this->assertSame( [ 'lgname' => 'Name' ], $this->requests[0][1]['postData'] );
	}

	public function testPostWithoutHttpsIsRefusedBeforeAnythingIsSent(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'ok', null ] ], 1000, '' );

		try {
			$fetcher->post( 'http://example.org/w/api.php', [ 'lgpassword' => 'hunter2' ] );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::LoginInsecure, $e->kind );
			$this->assertSame( [], $this->requests );
			return;
		}

		$this->fail( 'The post was sent' );
	}

	public function testPostIsNeverRedirected(): void {
		$fetcher = $this->newFetcher(
			[ [ 307, '', 'https://example.org/elsewhere' ], [ 200, 'ok', null ] ],
			1000,
			''
		);

		try {
			$fetcher->post( 'https://example.org/w/api.php', [ 'lgpassword' => 'hunter2' ] );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::BadResponse, $e->kind );
			$this->assertCount( 1, $this->requests );
			return;
		}

		$this->fail( 'The post was redirected' );
	}

	public function testFilesOfFandomAreAskedForFromFandom(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'file', null ], [ 200, 'page', null ] ], 1000, '' );
		$path = tempnam( sys_get_temp_dir(), 'requestimport-test' );

		try {
			$fetcher->download( 'https://static.wikia.nocookie.net/terraria/A.png', $path, 1000, null );
			$fetcher->fetch( 'https://terraria.fandom.com/api.php' );
		} finally {
			unlink( $path );
		}

		$this->assertSame( [ 'Referer' => 'https://fandom.com' ], $this->headers[0] );
		$this->assertSame( [], $this->headers[1] );
	}

	public function testFilesOfOtherWikisAreAskedForWithoutAReferer(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'file', null ] ], 1000, '' );
		$path = tempnam( sys_get_temp_dir(), 'requestimport-test' );

		try {
			$fetcher->download( 'https://example.org/images/A.png', $path, 1000, null );
		} finally {
			unlink( $path );
		}

		$this->assertSame( [], $this->headers[0] );
	}

	public function testSessionLoggedInThroughTheAppOfFandomAsksAsTheApp(): void {
		$fetcher = $this->newFetcher(
			[ [ 200, '{}', null ], [ 200, 'page', null ], [ 200, 'page', null ] ],
			1000,
			''
		);
		$session = $fetcher->newSession();
		$other = $fetcher->newSession();

		$session->post( RemotePlatform::FANDOM_LOGIN_URL, [ 'username' => 'Name', 'password' => 'hunter2' ] );
		$session->fetch( 'https://terraria.fandom.com/api.php' );
		$other->fetch( 'https://terraria.fandom.com/api.php' );

		$this->assertSame( [], $this->headers[0] );
		$this->assertSame( [ 'X-Requested-With' => 'com.android.chrome' ], $this->headers[1] );
		$this->assertSame( [], $this->headers[2] );
	}

	/** @return list<array{string, string}> The cookies that were given to the jar, and what they were for. */
	private function readCookies( HttpRemoteFetcher $session, string $url ): array {
		$given = [];
		$jar = $this->createMock( CookieJar::class );
		$jar->method( 'parseCookieResponseHeader' )->willReturnCallback(
			static function ( string $cookie, string $domain ) use ( &$given ): void {
				$given[] = [ $cookie, $domain ];
			}
		);

		$this->cookieJar = $jar;
		$session->fetch( $url );

		return $given;
	}

	public function testCookiesOfFandomAreGivenForEveryWikiOfFandom(): void {
		$fetcher = $this->newFetcher( [ [ 200, '{}', null ] ], 1000, '' );
		$this->responseHeaders = [ 'set-cookie' => [
			'access_token=abc; Domain=fandom.com; Path=/',
			'other=1; domain=FANDOM.com',
			'kept=2; Domain=.fandom.com',
		] ];

		$given = $this->readCookies( $fetcher->newSession(), 'https://services.fandom.com/whoami' );

		$this->assertSame( [
			[ 'access_token=abc; Domain=.fandom.com; Path=/', 'services.fandom.com' ],
			[ 'other=1; Domain=.fandom.com', 'services.fandom.com' ],
			[ 'kept=2; Domain=.fandom.com', 'services.fandom.com' ],
		], $given );
	}

	public function testCookiesOfOtherSitesAreLeftAsTheyAre(): void {
		$fetcher = $this->newFetcher( [ [ 200, '{}', null ] ], 1000, '' );
		$this->responseHeaders = [ 'set-cookie' => [ 'a=b; Domain=example.org' ] ];

		$this->assertSame( [], $this->readCookies( $fetcher->newSession(), 'https://example.org/w/api.php' ) );
	}

	public function testCookiesAreNotKeptWhenTheRequestIsNotOfASession(): void {
		$fetcher = $this->newFetcher( [ [ 200, '{}', null ] ], 1000, '' );
		$this->responseHeaders = [ 'set-cookie' => [ 'a=b; Domain=fandom.com' ] ];

		$this->assertSame( [], $this->readCookies( $fetcher, 'https://terraria.fandom.com/api.php' ) );
	}

	public function testOrdinaryFetchSendsNoFields(): void {
		$fetcher = $this->newFetcher( [ [ 200, 'ok', null ] ], 1000, '' );
		$fetcher->fetch( 'https://example.org/w/api.php' );

		$this->assertArrayNotHasKey( 'postData', $this->requests[0][1] );
		$this->assertArrayNotHasKey( 'method', $this->requests[0][1] );
	}
}
