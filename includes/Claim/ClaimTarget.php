<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Claim;

use MediaWiki\User\User;

/** An account that an import made for a user of the imported wiki, and where that user is to be found. */
final readonly class ClaimTarget {

	/**
	 * @param User $user The account here.
	 * @param string $source The address that the imported wiki was asked for with.
	 * @param int $remoteId The ID that the user has on the imported wiki.
	 */
	public function __construct(
		public User $user,
		public string $source,
		public int $remoteId,
	) {
	}
}
