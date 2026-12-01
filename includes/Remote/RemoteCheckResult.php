<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What comparing one kind of content with the wiki that it came from found. */
final readonly class RemoteCheckResult {

	/**
	 * @param string $name What was compared, such as "Edits".
	 * @param int $checked How many of them were compared.
	 * @param int $problems How many of them are not as they are on the wiki, after what could be put right was.
	 * @param int $repaired How many of them were not here or were not the same, and were put right.
	 * @param list<string> $examples What differs, for the first few that do or did.
	 * @param string $error Why the comparison could not be finished, or empty if it was.
	 */
	public function __construct(
		public string $name,
		public int $checked,
		public int $problems,
		public int $repaired,
		public array $examples,
		public string $error,
	) {
	}

	/** A comparison that could not be made. */
	public static function newFailed( string $name, string $error ): self {
		return new self( $name, 0, 0, 0, [], $error );
	}
}
