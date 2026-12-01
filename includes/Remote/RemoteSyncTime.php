<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Wikimedia\Timestamp\TimestampFormat;
use function max;
use function wfTimestamp;

/** Works out where to start reading the wiki from, for a part that was read before. */
final class RemoteSyncTime {

	/** How many seconds before the time that was reached the next read starts, as edits do not arrive in order. */
	private const int OVERLAP = 86400;

	/**
	 * @param ?string $reached The time that a part was read up to, as a time of MediaWiki, or null if it was not read.
	 * @return ?string The time to start reading from, as the wiki writes a time, or null to start from the beginning.
	 */
	public static function getStart( ?string $reached ): ?string {
		if ( $reached === null ) {
			return null;
		}

		$start = max( 0, (int)wfTimestamp( TimestampFormat::UNIX, $reached ) - self::OVERLAP );
		return (string)wfTimestamp( TimestampFormat::ISO_8601, $start );
	}
}
