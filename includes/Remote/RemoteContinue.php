<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;
use function is_int;
use function is_string;

/** Reads what a wiki says has to be sent back to get the next part of a long answer. */
final class RemoteContinue {

	/**
	 * @param array<string, mixed> $response
	 * @return array<string, string|int> Empty if there is no more to read.
	 */
	public static function fromResponse( array $response ): array {
		$continue = [];
		foreach ( is_array( $response['continue'] ?? null ) ? $response['continue'] : [] as $key => $value ) {
			if ( is_string( $value ) || is_int( $value ) ) {
				$continue[(string)$key] = $value;
			}
		}

		return $continue;
	}
}
