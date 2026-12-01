<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

interface HostResolver {

	/** @return list<string> The IPv4 and IPv6 addresses of a host name, or none if it does not resolve. */
	public function resolve( string $host ): array;
}
