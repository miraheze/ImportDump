<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;
use function parse_url;
use function rtrim;
use function str_starts_with;

final class RemoteUrl {

	/** The scheme, host and port of an address, without a path. */
	public static function getOrigin( string $url ): ?string {
		$parts = parse_url( $url );
		if ( !is_array( $parts ) || !isset( $parts['scheme'] ) || !isset( $parts['host'] ) ) {
			return null;
		}

		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		return $parts['scheme'] . '://' . $parts['host'] . $port;
	}

	/** Turns an address that was found on a page or in a redirect into a full address. */
	public static function resolve( string $base, string $reference ): ?string {
		$parts = parse_url( $reference );
		if ( !is_array( $parts ) ) {
			return null;
		}

		if ( isset( $parts['scheme'] ) ) {
			return $reference;
		}

		$baseParts = parse_url( $base );
		if ( !is_array( $baseParts ) || !isset( $baseParts['scheme'] ) ) {
			return null;
		}

		if ( str_starts_with( $reference, '//' ) ) {
			return $baseParts['scheme'] . ':' . $reference;
		}

		$origin = self::getOrigin( $base );
		if ( $origin !== null && str_starts_with( $reference, '/' ) ) {
			return rtrim( $origin, '/' ) . $reference;
		}

		return null;
	}
}
