<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function implode;
use function is_array;
use function is_bool;
use function is_scalar;
use function is_string;

/**
 * Turns what a wiki says about a log action, in the form of its API, into what this wiki keeps for it.
 * Only the actions that are known are turned. For the others nothing is kept, and the line still says who
 * did what to which page.
 */
final class RemoteLogParams {

	/** The types of logs that are imported. */
	public const array TYPES = [ 'block', 'delete', 'merge', 'move', 'protect', 'rights' ];

	/**
	 * @param string $type
	 * @param string $action
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	public static function convert( string $type, string $action, array $params ): array {
		return match ( $type ) {
			'block' => self::convertBlock( $action, $params ),
			'merge' => self::convertMerge( $params ),
			'move' => self::convertMove( $action, $params ),
			'protect' => self::convertProtect( $action, $params ),
			'rights' => self::convertRights( $params ),
			default => [],
		};
	}

	/**
	 * @param string $action
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private static function convertBlock( string $action, array $params ): array {
		if ( $action === 'unblock' ) {
			return [];
		}

		return [
			'5::duration' => self::getString( $params, 'duration' ),
			'6::flags' => is_array( $params['flags'] ?? null ) ? implode( ',', $params['flags'] ) : '',
		];
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private static function convertMerge( array $params ): array {
		return [
			'4::dest' => self::getTitle( $params, 'dest' ),
			'5::mergepoint' => self::getString( $params, 'mergepoint' ),
		];
	}

	/**
	 * @param string $action
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private static function convertMove( string $action, array $params ): array {
		if ( $action !== 'move' && $action !== 'move_redir' ) {
			return [];
		}

		return [
			'4::target' => self::getTitle( $params, 'target' ),
			'5::noredir' => ( $params['suppressredirect'] ?? false ) === true ? '1' : '0',
		];
	}

	/**
	 * @param string $action
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private static function convertProtect( string $action, array $params ): array {
		return match ( $action ) {
			'move_prot' => [ '4::oldtitle' => self::getTitle( $params, 'oldtitle' ) ],
			'protect', 'modify' => [
				'4::description' => self::getString( $params, 'description' ),
				'5::cascade' => ( $params['cascade'] ?? false ) === true ? 'cascade' : '',
			],
			default => [],
		};
	}

	/**
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private static function convertRights( array $params ): array {
		return [
			'4::oldgroups' => self::getList( $params, 'oldgroups' ),
			'5::newgroups' => self::getList( $params, 'newgroups' ),
		];
	}

	/** @param array<string, mixed> $params */
	private static function getString( array $params, string $key ): string {
		$value = $params[$key] ?? '';
		return is_scalar( $value ) && !is_bool( $value ) ? (string)$value : '';
	}

	/** @param array<string, mixed> $params */
	private static function getTitle( array $params, string $key ): string {
		return self::getString( $params, "{$key}_title" );
	}

	/**
	 * @param array<string, mixed> $params
	 * @return list<string>
	 */
	private static function getList( array $params, string $key ): array {
		$list = [];
		foreach ( is_array( $params[$key] ?? null ) ? $params[$key] : [] as $value ) {
			if ( is_string( $value ) ) {
				$list[] = $value;
			}
		}

		return $list;
	}
}
