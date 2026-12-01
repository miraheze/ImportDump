<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What an import did with the files that were deleted on the wiki that is imported. */
final readonly class RemoteDeletedFilesResult {

	/**
	 * @param int $added How many versions were put in the table of deleted files.
	 * @param int $skipped How many versions could not be put in it, such as when the wiki hides them.
	 * @param int $missing How many versions in the table have no file, as the wiki did not give it.
	 */
	public function __construct(
		public int $added,
		public int $skipped,
		public int $missing,
	) {
	}
}
