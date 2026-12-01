<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Wikimedia\AtEase\AtEase;
use function array_unique;
use function array_values;
use function is_array;
use const DNS_AAAA;

class DnsHostResolver implements HostResolver {

	/** @inheritDoc */
	public function resolve( string $host ): array {
		$addresses = AtEase::quietCall( 'gethostbynamel', $host );
		$addresses = is_array( $addresses ) ? $addresses : [];

		$records = AtEase::quietCall( 'dns_get_record', $host, DNS_AAAA );
		foreach ( is_array( $records ) ? $records : [] as $record ) {
			if ( isset( $record['ipv6'] ) ) {
				$addresses[] = $record['ipv6'];
			}
		}

		return array_values( array_unique( $addresses ) );
	}
}
