<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use SensitiveParameter;

interface RemoteFetcher {

	/**
	 * @return string The body of the answer.
	 * @throws RemoteWikiException If the address cannot be fetched or does not give an answer.
	 */
	public function fetch( string $url ): string;

	/**
	 * Sends fields to an address, which is only done over https and never follows a redirect, so that
	 * what is sent cannot end up anywhere else.
	 *
	 * @param array<string, string|int> $fields
	 * @return string The body of the answer.
	 * @throws RemoteWikiException If the fields cannot be sent or the address does not give an answer.
	 */
	public function post( string $url, #[SensitiveParameter] array $fields ): string;

	/** A fetcher that keeps the cookies it is given, such as a login, apart from every other fetcher. */
	public function newSession(): self;
}
