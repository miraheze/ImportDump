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
	 * @param string $url
	 * @param array<string, string|int> $fields
	 * @return string The body of the answer.
	 * @throws RemoteWikiException If the fields cannot be sent or the address does not give an answer.
	 */
	public function post( string $url, #[SensitiveParameter] array $fields ): string;

	/**
	 * Saves what an address answers with in a file, which is not kept in memory so that it can be big.
	 *
	 * @param string $url
	 * @param string $path
	 * @param int $maxBytes The most bytes to save. An answer that is bigger fails.
	 * @param ?string $accept What to say that the answer is wanted as, or null to not say. Some services give
	 *  another format of a file than the one that was asked for unless the format is named.
	 * @throws RemoteWikiException If the address cannot be fetched or its answer is too big.
	 */
	public function download( string $url, string $path, int $maxBytes, ?string $accept ): void;

	/** A fetcher that keeps the cookies it is given, such as a login, apart from every other fetcher. */
	public function newSession(): self;
}
