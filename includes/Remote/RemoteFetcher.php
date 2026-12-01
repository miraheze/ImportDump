<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

interface RemoteFetcher {

	/**
	 * @return string The body of the answer.
	 * @throws RemoteWikiException If the address cannot be fetched or does not give an answer.
	 */
	public function fetch( string $url ): string;
}
