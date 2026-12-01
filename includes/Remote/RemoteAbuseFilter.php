<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function array_filter;
use function array_values;
use function explode;
use function is_string;

/** A filter of the Abuse Filter extension on the wiki that is imported. */
final readonly class RemoteAbuseFilter {

	/**
	 * @param int $id The ID of the filter on the imported wiki.
	 * @param string $name What the filter is called.
	 * @param string $rules The text of the filter that says what it matches.
	 * @param string $comments The notes that the editors of the filter wrote.
	 * @param list<string> $actions The names of what the filter does when it matches.
	 * @param bool $private Whether the rules are only for those who may see private filters.
	 * @param bool $deleted
	 */
	public function __construct(
		public int $id,
		public string $name,
		public string $rules,
		public string $comments,
		public array $actions,
		public bool $private,
		public bool $deleted,
	) {
	}

	/**
	 * @param array<string, mixed> $row One of the filters of an answer of list=abusefilters.
	 * @return ?self Null if the rules are not given, which is so for a private filter that the login may not see.
	 */
	public static function newFromApi( array $row ): ?self {
		if ( !isset( $row['id'] ) || !is_string( $row['pattern'] ?? null ) || $row['pattern'] === '' ) {
			return null;
		}

		$actions = is_string( $row['actions'] ?? null ) ?
			array_values( array_filter(
				explode( ',', $row['actions'] ),
				static fn ( string $name ): bool => $name !== ''
			) ) :
			[];

		return new self(
			(int)$row['id'],
			(string)( $row['description'] ?? '' ),
			$row['pattern'],
			(string)( $row['comments'] ?? '' ),
			$actions,
			( $row['private'] ?? false ) === true,
			( $row['deleted'] ?? false ) === true
		);
	}
}
