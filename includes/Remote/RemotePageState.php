<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Page\WikiPage;
use MediaWiki\Revision\RevisionRecord;

/** What is known about a page while the edits of a batch are written to it. */
final class RemotePageState {

	/** The time of the edit that was written last, and its ID. */
	public ?string $lastTime = null;

	public ?int $lastId = null;

	/** The newest edit of the batch that the page is to be pointed at, if it is newer than what the page has. */
	public ?RevisionRecord $newest = null;

	/**
	 * @param WikiPage $page
	 * @param int $id The ID of the page.
	 * @param bool $created Whether the page was made for the batch, so it has no edits other than those of the batch.
	 * @param int $latestId The edit that the page had as its latest when the batch started, or 0.
	 * @param ?string $latestTime The time of that edit, or null if there was none.
	 */
	public function __construct(
		public readonly WikiPage $page,
		public readonly int $id,
		public readonly bool $created,
		public readonly int $latestId,
		public readonly ?string $latestTime,
	) {
	}
}
