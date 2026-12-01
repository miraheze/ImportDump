<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use Miraheze\RequestImport\Remote\HostResolver;

class FakeHostResolver implements HostResolver {

	/** @param array<string, list<string>> $hosts The addresses of each host name that resolves. */
	public function __construct(
		private readonly array $hosts,
	) {
	}

	/** @inheritDoc */
	public function resolve( string $host ): array {
		return $this->hosts[$host] ?? [];
	}
}
