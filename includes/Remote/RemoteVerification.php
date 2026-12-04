<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** How close the imported wiki is to the wiki that it was imported from, as far as that could be checked. */
final readonly class RemoteVerification {

	/**
	 * @param int $revisionsExpected How many edits the wiki says it has had.
	 * @param int $revisionsImported How many edits this wiki has from it, of pages that exist and that were deleted.
	 * @param int $pagesExpected How many pages the wiki says it has.
	 * @param int $pagesImported How many pages this wiki has from it.
	 * @param int $filesExpected How many files the wiki says it has.
	 * @param int $filesPresent How many files this wiki has.
	 * @param list<RemoteCheckResult> $checks What was compared one by one, for each kind of content.
	 * @param string $error Why the counts could not be read, or empty if they were.
	 */
	public function __construct(
		public int $revisionsExpected,
		public int $revisionsImported,
		public int $pagesExpected,
		public int $pagesImported,
		public int $filesExpected,
		public int $filesPresent,
		public array $checks,
		public string $error,
	) {
	}
}
