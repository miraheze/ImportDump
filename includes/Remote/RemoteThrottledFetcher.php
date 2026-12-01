<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Closure;
use SensitiveParameter;
use function ceil;
use function hrtime;
use function max;
use function min;

/**
 * Reads a wiki at the pace that its service allows: it waits between requests, and when the wiki says to slow
 * down, is busy or does not answer in time, it waits longer each time and tries again, before giving up.
 */
class RemoteThrottledFetcher implements RemoteFetcher {

	/** How many seconds to wait before each try again, for a wiki on no service that is known. */
	private const array DEFAULT_DELAYS = [ 2, 10, 30 ];

	/** The most seconds to wait because a wiki asked for it, so that it cannot hold an import for long. */
	private const int MAX_RETRY_AFTER = 60;

	/** The time that the last request ended, in milliseconds, or null before the first one. */
	private ?float $lastRequest = null;

	/**
	 * @param RemoteFetcher $fetcher
	 * @param RemotePlatform $platform
	 * @param Closure(int): void $sleep Waits for as many milliseconds as it is given.
	 */
	public function __construct(
		private readonly RemoteFetcher $fetcher,
		private readonly RemotePlatform $platform,
		private readonly Closure $sleep,
	) {
	}

	/** @inheritDoc */
	public function fetch( string $url ): string {
		return $this->run( fn (): string => $this->fetcher->fetch( $url ) );
	}

	/** @inheritDoc */
	public function download( string $url, string $path, int $maxBytes, ?string $accept ): void {
		$this->run( fn (): string => $this->downloadAndGiveEmpty( $url, $path, $maxBytes, $accept ) );
	}

	/** @inheritDoc */
	public function post( string $url, #[SensitiveParameter] array $fields ): string {
		return $this->run( fn (): string => $this->fetcher->post( $url, $fields ) );
	}

	/** @inheritDoc */
	public function newSession(): RemoteFetcher {
		return new self( $this->fetcher->newSession(), $this->platform, $this->sleep );
	}

	private function downloadAndGiveEmpty( string $url, string $path, int $maxBytes, ?string $accept ): string {
		$this->fetcher->download( $url, $path, $maxBytes, $accept );
		return '';
	}

	/**
	 * @param callable(): string $request
	 * @throws RemoteWikiException
	 */
	private function run( callable $request ): string {
		$attempt = 0;

		while ( true ) {
			$this->pause();

			try {
				$result = $request();
				$this->lastRequest = hrtime( true ) / 1e6;
				return $result;
			} catch ( RemoteWikiException $e ) {
				$this->lastRequest = hrtime( true ) / 1e6;
				$delays = $this->platform->retryDelays ?: self::DEFAULT_DELAYS;
				$wait = $delays[$attempt] ?? null;
				if ( !( $e->transient || $e->kind === PreflightProblemKind::RateLimited ) || $wait === null ) {
					throw $e;
				}

				$wait = max( $wait, min( $e->retryAfter ?? 0, self::MAX_RETRY_AFTER ) );
				( $this->sleep )( $wait * 1000 );
				$attempt++;
			}
		}
	}

	private function pause(): void {
		if ( $this->lastRequest === null || $this->platform->delay <= 0 ) {
			return;
		}

		$remaining = $this->platform->delay - ( hrtime( true ) / 1e6 - $this->lastRequest );
		if ( $remaining > 0 ) {
			( $this->sleep )( (int)ceil( $remaining ) );
		}
	}
}
