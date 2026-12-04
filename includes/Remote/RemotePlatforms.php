<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** The services that host many wikis, and the one that a wiki is on. */
final class RemotePlatforms {

	/** @return list<RemotePlatform> */
	public static function getAll(): array {
		return [
			new RemotePlatform(
				'fandom',
				[ 'fandom.com', 'wikia.org', 'wikia.com', 'gamepedia.com', 'wikia.nocookie.net' ],
				[ '/api.php' ],
				1000,
				[ 5, 20, 60 ]
			),
			new RemotePlatform( 'wiki.gg', [ 'wiki.gg' ], [ '/api.php', '/w/api.php' ], 1000, [ 5, 20, 60 ] ),
		];
	}

	/** The service that the wiki of an address is on, or the way to read any other wiki. */
	public static function find( string $url ): RemotePlatform {
		foreach ( self::getAll() as $platform ) {
			if ( $platform->matches( $url ) ) {
				return $platform;
			}
		}

		return RemotePlatform::newGeneric();
	}
}
