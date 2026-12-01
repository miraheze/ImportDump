<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_string;

/** An interwiki prefix of the wiki that is imported, and the address that it leads to. */
final readonly class RemoteInterwiki {

	/**
	 * @param string $prefix
	 * @param string $url The address, with $1 where the title goes.
	 * @param string $api The address of the API of the wiki that it leads to, or empty if it has none.
	 * @param bool $interlanguage Whether it leads to the same wiki in another language.
	 */
	public function __construct(
		public string $prefix,
		public string $url,
		public string $api,
		public bool $interlanguage,
	) {
	}

	/**
	 * @param array<string, mixed> $row One of the prefixes of an answer with siprop=interwikimap.
	 * @return ?self Null if the row has no prefix or address.
	 */
	public static function newFromApi( array $row ): ?self {
		if ( !is_string( $row['prefix'] ?? null ) || !is_string( $row['url'] ?? null ) ) {
			return null;
		}

		return new self(
			$row['prefix'],
			$row['url'],
			is_string( $row['api'] ?? null ) ? $row['api'] : '',
			is_string( $row['language'] ?? null ) && $row['language'] !== ''
		);
	}
}
