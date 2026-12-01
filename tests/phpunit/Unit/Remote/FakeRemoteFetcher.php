<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteFetcher;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use function str_starts_with;

class FakeRemoteFetcher implements RemoteFetcher {

	/** @var list<string> */
	public array $requested = [];

	/**
	 * @param array<string, string|RemoteWikiException> $responses What each address that starts with a key
	 * answers with, or what is thrown. An address with no key is unreachable.
	 */
	public function __construct(
		private readonly array $responses,
	) {
	}

	/** @inheritDoc */
	public function fetch( string $url ): string {
		$this->requested[] = $url;

		foreach ( $this->responses as $prefix => $response ) {
			if ( !str_starts_with( $url, $prefix ) ) {
				continue;
			}

			if ( $response instanceof RemoteWikiException ) {
				throw $response;
			}

			return $response;
		}

		throw new RemoteWikiException( PreflightProblemKind::Unreachable, "Nothing for $url" );
	}
}
