<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Closure;
use SensitiveParameter;
use function ceil;
use function hrtime;

/**
 * Reads a wiki at the pace that its service allows: it waits between requests, and when the wiki says to slow
 * down it waits and tries again, a few times, before giving up.
 */
class RemoteThrottledFetcher implements RemoteFetcher {

	/** The time that the last request ended, in milliseconds, or null before the first one. */
	private ?float $lastRequest = null;

	/**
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
	public function download( string $url, string $path, int $maxBytes ): void {
		$this->run( fn (): string => $this->downloadAndGiveEmpty( $url, $path, $maxBytes ) );
	}

	/** @inheritDoc */
	public function post( string $url, #[SensitiveParameter] array $fields ): string {
		return $this->run( fn (): string => $this->fetcher->post( $url, $fields ) );
	}

	/** @inheritDoc */
	public function newSession(): RemoteFetcher {
		return new self( $this->fetcher->newSession(), $this->platform, $this->sleep );
	}

	private function downloadAndGiveEmpty( string $url, string $path, int $maxBytes ): string {
		$this->fetcher->download( $url, $path, $maxBytes );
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
				$wait = $this->platform->retryDelays[$attempt] ?? null;
				if ( $e->kind !== PreflightProblemKind::RateLimited || $wait === null ) {
					throw $e;
				}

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
