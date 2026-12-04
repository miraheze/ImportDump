<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What was brought up to date from the logs of a wiki that was imported before. */
final readonly class RemoteReplayResult {

	/**
	 * @param int $moved How many pages were moved to the title that they have now.
	 * @param int $archived How many pages were deleted here, as they were deleted there.
	 * @param int $restored How many edits were taken out of the archive, as they were restored there.
	 * @param int $protections How many restrictions were put on pages and titles again.
	 * @param int $merged How many edits were put on another page, as their history was merged there.
	 */
	public function __construct(
		public int $moved,
		public int $archived,
		public int $restored,
		public int $protections,
		public int $merged,
	) {
	}
}
