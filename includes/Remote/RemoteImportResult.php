<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What an import of the pages of a wiki from its address did. */
final readonly class RemoteImportResult {

	/**
	 * @param int $added How many edits were added.
	 * @param int $skipped How many edits could not be added, such as when their text is hidden or their
	 *  content model is not on this wiki.
	 * @param int $deletedAdded How many edits of deleted pages were put in the archive.
	 * @param int $deletedSkipped How many edits of deleted pages could not be put in the archive.
	 * @param RemoteDeletedFilesResult $deletedFiles What was done with the files that were deleted.
	 * @param int $filesAdded How many versions of files were uploaded.
	 * @param int $filesSkipped How many versions of files could not be uploaded, such as when they are too big
	 *  or are not allowed.
	 * @param int $logsAdded How many lines of the logs were added.
	 * @param int $logsSkipped How many lines of the logs could not be added.
	 * @param RemoteReplayResult $replay What was brought up to date from the logs, which is nothing for an import that
	 *  read the wiki from the start.
	 * @param RemoteExtrasResult $extras What was done with the extra content that was asked for.
	 * @param array<string, int> $unsupported What this wiki cannot keep of the edits, such as a content model or
	 *  a slot that it does not have, by name, and how many edits have it.
	 * @param list<string> $notices What was left out, and why, as the wiki did not let it be read.
	 * @param RemoteVerification $verification How close this wiki is to the wiki that it was imported from.
	 * @param ?string $resumedFrom The time that an import before this one had reached, as a time of MediaWiki, or null
	 *  if this one read the wiki from the start.
	 */
	public function __construct(
		public int $added,
		public int $skipped,
		public int $deletedAdded,
		public int $deletedSkipped,
		public RemoteDeletedFilesResult $deletedFiles,
		public int $filesAdded,
		public int $filesSkipped,
		public int $logsAdded,
		public int $logsSkipped,
		public RemoteReplayResult $replay,
		public RemoteExtrasResult $extras,
		public array $unsupported,
		public array $notices,
		public RemoteVerification $verification,
		public ?string $resumedFrom,
	) {
	}
}
