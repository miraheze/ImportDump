<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** The page and the edit that an edit of the imported wiki became on this wiki. */
final readonly class RemoteWritten {

	public function __construct(
		public int $pageId,
		public int $revisionId,
		/** Whether the edit was added, or was already there. */
		public bool $added,
	) {
	}
}
