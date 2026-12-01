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
	 * @param int $filesExpected How many files the wiki lists.
	 * @param int $filesPresent How many of those files this wiki has.
	 * @param int $sampled How many edits were compared with the ones on the wiki.
	 * @param int $matched How many of those are the same, in time and text.
	 * @param list<string> $mismatches What differed, for the first few that did.
	 * @param string $error Why the check could not be finished, or empty if it was.
	 */
	public function __construct(
		public int $revisionsExpected,
		public int $revisionsImported,
		public int $pagesExpected,
		public int $pagesImported,
		public int $filesExpected,
		public int $filesPresent,
		public int $sampled,
		public int $matched,
		public array $mismatches,
		public string $error,
	) {
	}
}
