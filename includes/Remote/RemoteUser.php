<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function array_filter;
use function array_values;
use function is_array;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function trim;

/** A user of the wiki that is imported. */
final readonly class RemoteUser {

	/**
	 * @param int $id The ID that the user has on the imported wiki.
	 * @param string $name
	 * @param string $registration As the wiki writes a time, or empty if it does not say.
	 * @param int $editCount
	 * @param list<string> $groups The groups that the user has there without an end date.
	 */
	public function __construct(
		public int $id,
		public string $name,
		public string $registration,
		public int $editCount,
		public array $groups,
	) {
	}

	/**
	 * @param array<string, mixed> $row One of the users of an answer with list=users.
	 * @return ?self Null if the user does not exist, is hidden, or has no name or ID.
	 */
	public static function newFromApi( array $row ): ?self {
		$id = $row['userid'] ?? null;
		$name = $row['name'] ?? null;
		if ( !is_int( $id ) || $id <= 0 || !is_string( $name ) || trim( $name ) === '' ||
			( $row['hidden'] ?? false ) !== false
		) {
			return null;
		}

		$groups = [];
		$memberships = is_array( $row['groupmemberships'] ?? null ) ? $row['groupmemberships'] : [];
		foreach ( $memberships as $membership ) {
			$expiry = is_array( $membership ) ? ( $membership['expiry'] ?? 'infinity' ) : null;
			if ( is_string( $membership['group'] ?? null ) && ( $expiry === 'infinity' || $expiry === null ) ) {
				$groups[] = $membership['group'];
			}
		}

		return new self(
			$id,
			$name,
			is_string( $row['registration'] ?? null ) ? $row['registration'] : '',
			is_numeric( $row['editcount'] ?? null ) ? max( 0, (int)$row['editcount'] ) : 0,
			array_values( array_filter( $groups, is_string( ... ) ) )
		);
	}
}
