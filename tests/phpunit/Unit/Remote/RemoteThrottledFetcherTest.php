<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemotePlatform;
use Miraheze\RequestImport\Remote\RemoteThrottledFetcher;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use function file_get_contents;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteThrottledFetcher
 */
class RemoteThrottledFetcherTest extends MediaWikiUnitTestCase {

	/** @var list<int> */
	private array $slept = [];

	private function newFetcher( FakeRemoteFetcher $inner, RemotePlatform $platform ): RemoteThrottledFetcher {
		$this->slept = [];
		return new RemoteThrottledFetcher( $inner, $platform, function ( int $milliseconds ): void {
			$this->slept[] = $milliseconds;
		} );
	}

	public function testRequestsAreSpacedByTheDelay(): void {
		$fetcher = $this->newFetcher(
			new FakeRemoteFetcher( [ 'https://example.org/' => 'ok' ] ),
			new RemotePlatform( 'test', [], [], 1000, [] )
		);

		$fetcher->fetch( 'https://example.org/a' );
		$this->assertSame( [], $this->slept );

		$fetcher->fetch( 'https://example.org/b' );
		$this->assertCount( 1, $this->slept );
		$this->assertGreaterThan( 0, $this->slept[0] );
		$this->assertLessThanOrEqual( 1000, $this->slept[0] );
	}

	public function testNothingWaitsWithoutADelay(): void {
		$fetcher = $this->newFetcher(
			new FakeRemoteFetcher( [ 'https://example.org/' => 'ok' ] ),
			RemotePlatform::newGeneric()
		);

		$fetcher->fetch( 'https://example.org/a' );
		$fetcher->fetch( 'https://example.org/b' );

		$this->assertSame( [], $this->slept );
	}

	public function testRequestIsTriedAgainAfterBeingToldToSlowDown(): void {
		$limited = new RemoteWikiException( PreflightProblemKind::RateLimited, 'slow down' );
		$inner = new class( [ 'https://example.org/' => $limited ] ) extends FakeRemoteFetcher {

			private int $calls = 0;

			/** @inheritDoc */
			public function fetch( string $url ): string {
				if ( ++$this->calls < 3 ) {
					parent::fetch( $url );
				}

				return 'finally';
			}
		};

		$fetcher = $this->newFetcher( $inner, new RemotePlatform( 'test', [], [], 0, [ 5, 20 ] ) );

		$this->assertSame( 'finally', $fetcher->fetch( 'https://example.org/a' ) );
		$this->assertSame( [ 5000, 20000 ], $this->slept );
	}

	public function testRequestGivesUpAfterTheLastDelay(): void {
		$limited = new RemoteWikiException( PreflightProblemKind::RateLimited, 'slow down' );
		$fetcher = $this->newFetcher(
			new FakeRemoteFetcher( [ 'https://example.org/' => $limited ] ),
			new RemotePlatform( 'test', [], [], 0, [ 5 ] )
		);

		try {
			$fetcher->fetch( 'https://example.org/a' );
			$this->fail( 'The wiki was read' );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::RateLimited, $e->kind );
			$this->assertSame( [ 5000 ], $this->slept );
		}
	}

	public function testOtherProblemsAreNotTriedAgain(): void {
		$fetcher = $this->newFetcher(
			new FakeRemoteFetcher( [] ),
			new RemotePlatform( 'test', [], [], 0, [ 5, 20 ] )
		);

		try {
			$fetcher->fetch( 'https://example.org/a' );
			$this->fail( 'The wiki was read' );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::Unreachable, $e->kind );
			$this->assertSame( [], $this->slept );
		}
	}

	public function testDownloadsAreSpacedLikeOtherRequests(): void {
		$fetcher = $this->newFetcher(
			new FakeRemoteFetcher( [ 'https://example.org/' => 'file' ] ),
			new RemotePlatform( 'test', [], [], 1000, [] )
		);

		$path = tempnam( sys_get_temp_dir(), 'requestimport-test' );
		try {
			$fetcher->fetch( 'https://example.org/a' );
			$fetcher->download( 'https://example.org/b', $path, 100, null );

			$this->assertSame( 'file', file_get_contents( $path ) );
			$this->assertCount( 1, $this->slept );
		} finally {
			unlink( $path );
		}
	}

	public function testSessionsKeepTheThrottle(): void {
		$inner = new FakeRemoteFetcher( [ 'https://example.org/' => 'ok' ] );
		$fetcher = $this->newFetcher( $inner, new RemotePlatform( 'test', [], [], 1000, [] ) );

		$session = $fetcher->newSession();
		$session->fetch( 'https://example.org/a' );
		$session->fetch( 'https://example.org/b' );

		$this->assertSame( 1, $inner->sessions );
		$this->assertCount( 1, $this->slept );
	}

	public function testTimeoutIsTriedAgainWithLongerWaits(): void {
		$timeout = new RemoteWikiException( PreflightProblemKind::Unreachable, 'timed out', transient: true );
		$inner = new class( [ 'https://example.org/' => $timeout ] ) extends FakeRemoteFetcher {

			private int $calls = 0;

			/** @inheritDoc */
			public function fetch( string $url ): string {
				if ( ++$this->calls < 3 ) {
					parent::fetch( $url );
				}

				return 'finally';
			}
		};

		$fetcher = $this->newFetcher( $inner, RemotePlatform::newGeneric() );

		$this->assertSame( 'finally', $fetcher->fetch( 'https://example.org/a' ) );
		$this->assertSame( [ 2000, 10000 ], $this->slept );
	}

	public function testWaitAskedForByTheWikiIsKeptButLimited(): void {
		$busy = new RemoteWikiException( PreflightProblemKind::Unreachable, 'busy', transient: true, retryAfter: 600 );
		$fetcher = $this->newFetcher(
			new FakeRemoteFetcher( [ 'https://example.org/' => $busy ] ),
			new RemotePlatform( 'test', [], [], 0, [ 5 ] )
		);

		try {
			$fetcher->fetch( 'https://example.org/a' );
			$this->fail( 'The wiki was read' );
		} catch ( RemoteWikiException ) {
			$this->assertSame( [ 60000 ], $this->slept );
		}
	}
}
