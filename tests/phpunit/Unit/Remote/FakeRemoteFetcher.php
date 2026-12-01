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

	/** @var list<array{url: string, fields: array<string, string|int>}> */
	public array $posted = [];

	public int $sessions = 0;

	/**
	 * @param array<string, string|RemoteWikiException> $responses What each address that starts with a key
	 * answers with, or what is thrown. A post is looked up as 'POST ' and the address. An address with no key
	 * is unreachable.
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

	/** @inheritDoc */
	public function post( string $url, array $fields ): string {
		if ( !str_starts_with( $url, 'https://' ) ) {
			throw new RemoteWikiException( PreflightProblemKind::LoginInsecure, "$url does not use https" );
		}

		$this->posted[] = [ 'url' => $url, 'fields' => $fields ];
		return $this->fetch( "POST $url" );
	}

	/** @inheritDoc */
	public function newSession(): RemoteFetcher {
		$this->sessions++;
		return $this;
	}
}
