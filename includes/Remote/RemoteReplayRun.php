<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\User\ExternalUserNames;

/** What one replay of later changes works with, and how much it did so far. */
final class RemoteReplayRun {

	public int $moved = 0;

	public int $archived = 0;

	public int $restored = 0;

	public int $protections = 0;

	public int $merged = 0;

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target The database name of the wiki that is imported into.
	 * @param bool $preserveIds Whether the edits keep the IDs that they have on the imported wiki.
	 * @param ExternalUserNames $userNames
	 */
	public function __construct(
		public readonly RemoteFetcher $fetcher,
		public readonly RemoteWikiInfo $info,
		public readonly RemoteRequest $remote,
		public readonly string $target,
		public readonly bool $preserveIds,
		public readonly ExternalUserNames $userNames,
	) {
	}
}
