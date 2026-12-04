<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Wikimedia\IPUtils;
use function in_array;
use function is_array;
use function parse_url;
use function rtrim;
use function str_contains;
use function str_ends_with;
use function strtolower;
use function trim;

/**
 * Makes sure that an address is a public website before it is fetched, so that a request cannot be
 * used to reach the servers and services inside the network. The address is checked again for every
 * redirect. The name is resolved again by the HTTP client when it connects, so an egress proxy is
 * still the strongest protection against a name that changes in between.
 */
final class RemoteUrlGuard {

	private const array ALLOWED_PORTS = [ 80, 443 ];

	/** Ranges that are not on the public internet. */
	private const array BLOCKED_RANGES = [
		'0.0.0.0/8',
		'10.0.0.0/8',
		'100.64.0.0/10',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.0.0.0/24',
		'192.0.2.0/24',
		'192.168.0.0/16',
		'198.18.0.0/15',
		'198.51.100.0/24',
		'203.0.113.0/24',
		'224.0.0.0/4',
		'240.0.0.0/4',
		'::/128',
		'::1/128',
		'::ffff:0:0/96',
		'64:ff9b::/96',
		'100::/64',
		'2001::/32',
		'2001:db8::/32',
		'2002::/16',
		'fc00::/7',
		'fe80::/10',
		'ff00::/8',
	];

	/** Names that are only used inside a network, which a proxy would pass on to the server that has them. */
	private const array INTERNAL_SUFFIXES = [
		'.arpa', '.corp', '.home', '.internal', '.intranet', '.lan', '.local', '.localdomain', '.localhost',
	];

	/**
	 * @param HostResolver $resolver
	 * @param bool $proxied Whether requests go out through a proxy. A proxy looks names up itself, so a
	 *  name that this server cannot look up is not refused, as it would be for every wiki otherwise. The
	 *  proxy then has to refuse the servers and services inside the network.
	 */
	public function __construct(
		private readonly HostResolver $resolver,
		private readonly bool $proxied,
	) {
	}

	/** @throws RemoteWikiException If the address cannot be fetched. */
	public function assertSafe( string $url ): void {
		$parts = parse_url( $url );
		if ( !is_array( $parts ) || !isset( $parts['scheme'] ) || !isset( $parts['host'] ) ) {
			throw new RemoteWikiException( PreflightProblemKind::InvalidUrl, "Not a full address: $url" );
		}

		$scheme = strtolower( $parts['scheme'] );
		if ( !in_array( $scheme, [ 'http', 'https' ], true ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			throw new RemoteWikiException( PreflightProblemKind::InvalidUrl, "Not a plain web address: $url" );
		}

		$port = $parts['port'] ?? ( $scheme === 'https' ? 443 : 80 );
		if ( !in_array( $port, self::ALLOWED_PORTS, true ) ) {
			throw new RemoteWikiException( PreflightProblemKind::UnsafeHost, "Port $port is not allowed" );
		}

		$host = rtrim( trim( strtolower( $parts['host'] ), '[]' ), '.' );
		if ( str_contains( $host, ':' ) && !IPUtils::isValid( $host ) ) {
			throw new RemoteWikiException( PreflightProblemKind::InvalidUrl, "Not a usable address: $host" );
		}

		$addresses = IPUtils::isValid( $host ) ? [ $host ] : $this->resolver->resolve( $host );
		if ( $addresses === [] ) {
			if ( !$this->proxied || $this->isInternalName( $host ) ) {
				throw new RemoteWikiException( PreflightProblemKind::Unreachable, "Could not resolve $host" );
			}

			return;
		}

		foreach ( $addresses as $address ) {
			if ( IPUtils::isInRanges( $address, self::BLOCKED_RANGES ) ) {
				throw new RemoteWikiException( PreflightProblemKind::UnsafeHost, "$host leads to $address" );
			}
		}
	}

	private function isInternalName( string $host ): bool {
		if ( !str_contains( $host, '.' ) || $host === 'localhost' ) {
			return true;
		}

		foreach ( self::INTERNAL_SUFFIXES as $suffix ) {
			if ( str_ends_with( $host, $suffix ) ) {
				return true;
			}
		}

		return false;
	}
}
