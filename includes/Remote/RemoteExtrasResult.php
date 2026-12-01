<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What was done with the extra content that was asked for. */
final readonly class RemoteExtrasResult {

	/**
	 * @param int $abuseFiltersAdded How many filters were added, disabled.
	 * @param int $abuseFiltersSkipped How many filters could not be added.
	 * @param int $interwikiAdded How many interwiki prefixes were added.
	 * @param int $interwikiSkipped How many interwiki prefixes were not added, because they are here already or are
	 *  not valid.
	 * @param int $protectionsAdded How many restrictions were put on pages and titles.
	 * @param int $protectionsSkipped How many pages and titles had nothing put on them.
	 */
	public function __construct(
		public int $abuseFiltersAdded,
		public int $abuseFiltersSkipped,
		public int $interwikiAdded,
		public int $interwikiSkipped,
		public int $protectionsAdded,
		public int $protectionsSkipped,
	) {
	}
}
