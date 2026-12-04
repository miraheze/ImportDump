<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function Wikimedia\base_convert;

/** Compares the hash of an edit on this wiki with the one that the imported wiki gives. */
final class RemoteHash {

	/** The hash is hexadecimal on the imported wiki, and base 36 here. */
	public static function matches( string $local, string $remote ): bool {
		return $local === $remote || $local === base_convert( $remote, 16, 36, 31 );
	}
}
