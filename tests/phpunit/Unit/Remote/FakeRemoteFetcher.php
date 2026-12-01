<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteFetcher;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use function file_put_contents;
use function str_starts_with;
use function strlen;

class FakeRemoteFetcher implements RemoteFetcher {

	/** @var list<string> */
	public array $requested = [];

	/** @var array<string, ?string> What each file was asked to be downloaded as, by address. */
	public array $accepted = [];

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
	public function download( string $url, string $path, int $maxBytes, ?string $accept ): void {
		$this->accepted[$url] = $accept;

		$body = $this->fetch( $url );
		if ( strlen( $body ) > $maxBytes ) {
			throw new RemoteWikiException( PreflightProblemKind::BadResponse, "The answer of $url is too big" );
		}

		file_put_contents( $path, $body );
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
