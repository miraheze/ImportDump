<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What an import of the pages of a wiki from its address did. */
final readonly class RemoteImportResult {

	/**
	 * @param int $added How many edits were added.
	 * @param int $skipped How many edits could not be added, such as when their text is hidden or their
	 *  content model is not on this wiki.
	 * @param int $logsAdded How many lines of the logs were added.
	 * @param int $logsSkipped How many lines of the logs could not be added.
	 */
	public function __construct(
		public int $added,
		public int $skipped,
		public int $logsAdded,
		public int $logsSkipped,
	) {
	}
}
