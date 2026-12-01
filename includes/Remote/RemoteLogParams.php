<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\Title;
use function array_filter;
use function array_map;
use function array_values;
use function count;
use function explode;
use function implode;
use function is_array;
use function is_numeric;
use function is_string;
use function trim;
use function wfIsInfinity;
use function wfTimestamp;
use const ARRAY_FILTER_USE_KEY;
use const TS_MW;

/**
 * Turns what a wiki says about a log action, in the form of its API, into what this wiki keeps for it, the
 * same way as the grabbers of Weird Gloop do. A type that is not known has what the wiki said kept as it is.
 */
final class RemoteLogParams {

	/**
	 * @param string $type
	 * @param array<array-key, mixed> $params
	 * @return array<array-key, mixed>
	 */
	public static function convert( string $type, array $params ): array {
		$converted = [];
		switch ( $type ) {
			case 'move':
				if ( isset( $params['target_title'] ) ) {
					$converted['4::target'] = $params['target_title'];
				} elseif ( isset( $params['new_title'] ) ) {
					$converted['4::target'] = $params['new_title'];
				}

				$converted['5::noredir'] = (int)( isset( $params['suppressredirect'] ) ||
					isset( $params['suppressedredirect'] ) );
				break;
			case 'patrol':
				if ( isset( $params['curid'] ) ) {
					$converted['4::curid'] = (int)$params['curid'];
				} elseif ( isset( $params['cur'] ) ) {
					$converted['4::curid'] = (int)$params['cur'];
				}

				if ( isset( $params['previd'] ) ) {
					$converted['5::previd'] = (int)$params['previd'];
				} elseif ( isset( $params['prev'] ) ) {
					$converted['5::previd'] = (int)$params['prev'];
				}

				$converted['6::auto'] = (int)isset( $params['auto'] );
				break;
			case 'rights':
				if ( isset( $params['oldgroups'] ) ) {
					$converted['4::oldgroups'] = $params['oldgroups'];
				} elseif ( isset( $params['old'] ) ) {
					$converted['4::oldgroups'] = self::makeGroupArray( $params['old'] );
				}

				if ( isset( $params['newgroups'] ) ) {
					$converted['5::newgroups'] = $params['newgroups'];
				} elseif ( isset( $params['new'] ) ) {
					$converted['5::newgroups'] = self::makeGroupArray( $params['new'] );
				}

				foreach ( [ 'oldmetadata', 'newmetadata' ] as $key ) {
					if ( isset( $params[$key] ) ) {
						$converted[$key] = self::mapToTransformations(
							$params[$key],
							[],
							[ 'expiry' => null ],
							[]
						);
					}
				}
				break;
			case 'block':
				if ( isset( $params['duration'] ) ) {
					$converted['5::duration'] = $params['duration'];
				}

				if ( isset( $params['flags'] ) ) {
					$converted['6::flags'] = is_array( $params['flags'] ) ?
						implode( ',', $params['flags'] ) : $params['flags'];
				}
				break;
			case 'protect':
				if ( isset( $params['description'] ) ) {
					$converted['4::description'] = $params['description'];
				} elseif ( isset( $params['oldtitle_title'] ) ) {
					$converted['4::oldtitle'] = self::getPrefixedDBKey(
						(int)( $params['oldtitle_ns'] ?? 0 ),
						(string)$params['oldtitle_title']
					);
				}

				$converted['5:bool:cascade'] = isset( $params['cascade'] );
				if ( isset( $params['details'] ) ) {
					$converted['details'] = self::mapToTransformations(
						$params['details'],
						[ 'type', 'level' ],
						[ 'expiry' => 'infinite' ],
						[ 'cascade' ]
					);
				}
				break;
			case 'delete':
				if ( isset( $params['count'] ) ) {
					$converted[':assoc:count'] = $params['count'];
				}

				if ( isset( $params['type'] ) ) {
					$converted['4::type'] = $params['type'];
				}

				if ( isset( $params['ids'] ) ) {
					$converted['5::ids'] = $params['ids'];
				}

				if ( isset( $params['old'] ) ) {
					$converted['6::ofield'] = $params['old']['bitmask'] ?? null;
				}

				if ( isset( $params['new'] ) ) {
					$converted['7::nfield'] = $params['new']['bitmask'] ?? null;
				}
				break;
			case 'upload':
				if ( isset( $params['img_sha1'] ) ) {
					$converted['img_sha1'] = $params['img_sha1'];
				}

				if ( isset( $params['img_timestamp'] ) ) {
					$converted['img_timestamp'] = wfTimestamp( TS_MW, $params['img_timestamp'] );
				}
				break;
			case 'merge':
				if ( isset( $params['dest_title'] ) ) {
					$converted['4::dest'] = $params['dest_title'];
				}

				if ( isset( $params['mergepoint'] ) ) {
					$converted['5::mergepoint'] = wfTimestamp( TS_MW, $params['mergepoint'] );
				}
				break;
			case 'contentmodel':
				self::copy( $params, $converted, [ 'oldmodel' => '4::oldmodel', 'newmodel' => '5::newmodel' ] );
				break;
			case 'tag':
				self::copy( $params, $converted, [
					'revid' => '4::revid',
					'logid' => '5::logid',
					'tagsAdded' => '6:list:tagsAdded',
					'tagsAddedCount' => '7:number:tagsAddedCount',
					'tagsRemoved' => '8:list:tagsRemoved',
					'tagsRemovedCount' => '9:number:tagsRemovedCount',
					'initialTags' => 'initialTags',
				] );
				break;
			case 'managetags':
				self::copy( $params, $converted, [ 'tag' => '4::tag', 'count' => '5:number:count' ] );
				break;
			case 'renameuser':
				self::copy( $params, $converted, [
					'olduser' => '4::olduser',
					'newuser' => '5::newuser',
					'edits' => '6::edits',
				] );
				break;
			default:
				$converted = $params;
				break;
		}

		return $converted;
	}

	/**
	 * What the API gives as parameters when the wiki is so old that they are lines of text, as it numbers them.
	 *
	 * @param array<array-key, mixed> $params
	 * @return ?string The lines, or null if the parameters are not of that kind.
	 */
	public static function getLegacy( array $params ): ?string {
		if ( !$params ) {
			return null;
		}

		$numeric = array_filter(
			$params,
			static fn ( int|string $key ): bool => is_numeric( $key ),
			ARRAY_FILTER_USE_KEY
		);
		if ( count( $numeric ) !== count( $params ) ) {
			return null;
		}

		$lines = [];
		for ( $index = 0; isset( $params[(string)$index] ); $index++ ) {
			$lines[] = (string)$params[(string)$index];
		}

		return implode( "\n", $lines );
	}

	/**
	 * @param array<array-key, mixed> $from
	 * @param array<array-key, mixed> &$to
	 * @param array<string, string> $keys What to take, as the name it has and the name it gets.
	 */
	private static function copy( array $from, array &$to, array $keys ): void {
		foreach ( $keys as $name => $newName ) {
			if ( isset( $from[$name] ) ) {
				$to[$newName] = $from[$name];
			}
		}
	}

	private static function getPrefixedDBKey( int $namespace, string $title ): string {
		return Title::makeTitle( $namespace, $title )->getPrefixedDBkey();
	}

	private static function makeGroupArray( mixed $group ): mixed {
		if ( $group === '' ) {
			return [];
		}

		return is_string( $group ) ? array_map( trim( ... ), explode( ',', $group ) ) : $group;
	}

	/**
	 * @param mixed $origin A list of arrays.
	 * @param list<string> $passThroughKeys
	 * @param array<string, ?string> $timestampKeys Those that are times, and what a time that is never is made.
	 * @param list<string> $booleanKeys
	 * @return list<array<string, mixed>>
	 */
	private static function mapToTransformations(
		mixed $origin,
		array $passThroughKeys,
		array $timestampKeys,
		array $booleanKeys
	): array {
		$transform = static function ( mixed $item ) use ( $passThroughKeys, $timestampKeys, $booleanKeys ): array {
			$item = is_array( $item ) ? $item : [];
			$result = [];
			foreach ( $passThroughKeys as $key ) {
				if ( isset( $item[$key] ) ) {
					$result[$key] = $item[$key];
				}
			}

			foreach ( $timestampKeys as $key => $infinity ) {
				if ( isset( $item[$key] ) ) {
					$result[$key] = wfIsInfinity( $item[$key] ) ? $infinity : wfTimestamp( TS_MW, $item[$key] );
				}
			}

			foreach ( $booleanKeys as $key ) {
				$result[$key] = isset( $item[$key] );
			}

			return $result;
		};

		return array_map( $transform, array_values( is_array( $origin ) ? $origin : [] ) );
	}
}
