<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;
use function is_int;
use function is_string;

/** A block on the wiki that is imported, of a user, an address or a range of addresses. */
final readonly class RemoteBlock {

	/**
	 * @param string $target The name of the user, or the address or range that is blocked.
	 * @param int $userId The ID that the blocked user has on the imported wiki, or 0 for an address or range.
	 * @param string $by The name of the user that blocked.
	 * @param string $timestamp
	 * @param string $expiry As the wiki writes it, which is infinity if the block does not end.
	 * @param string $reason
	 * @param bool $noCreate Whether accounts cannot be made.
	 * @param bool $autoBlock
	 * @param bool $noEmail
	 * @param bool $allowUserTalk
	 * @param bool $anonOnly Whether only users that are not logged in are blocked.
	 * @param bool $hidden Whether the name of the user is hidden.
	 * @param bool $partial Whether only some pages, namespaces or actions are blocked.
	 * @param list<array{ns: int, title: string}> $pages The pages of a partial block.
	 * @param list<int> $namespaces The namespaces of a partial block.
	 * @param list<string> $actions The actions of a partial block.
	 */
	public function __construct(
		public string $target,
		public int $userId,
		public string $by,
		public string $timestamp,
		public string $expiry,
		public string $reason,
		public bool $noCreate,
		public bool $autoBlock,
		public bool $noEmail,
		public bool $allowUserTalk,
		public bool $anonOnly,
		public bool $hidden,
		public bool $partial,
		public array $pages,
		public array $namespaces,
		public array $actions,
	) {
	}

	/**
	 * @param array<string, mixed> $row One of the blocks of an answer with list=blocks.
	 * @return ?self Null for an autoblock, which cannot be copied, and for a block that cannot be read.
	 */
	public static function newFromApi( array $row ): ?self {
		if ( self::flag( $row, 'automatic' ) || !is_string( $row['user'] ?? null ) || $row['user'] === '' ||
			!is_string( $row['timestamp'] ?? null ) || !is_string( $row['expiry'] ?? null )
		) {
			return null;
		}

		$restrictions = is_array( $row['restrictions'] ?? null ) ? $row['restrictions'] : [];

		$pages = [];
		foreach ( is_array( $restrictions['pages'] ?? null ) ? $restrictions['pages'] : [] as $page ) {
			if ( is_array( $page ) && is_int( $page['ns'] ?? null ) && is_string( $page['title'] ?? null ) ) {
				$pages[] = [ 'ns' => $page['ns'], 'title' => $page['title'] ];
			}
		}

		$namespaces = [];
		foreach ( is_array( $restrictions['namespaces'] ?? null ) ? $restrictions['namespaces'] : [] as $namespace ) {
			if ( is_int( $namespace ) ) {
				$namespaces[] = $namespace;
			}
		}

		$actions = [];
		foreach ( is_array( $restrictions['actions'] ?? null ) ? $restrictions['actions'] : [] as $action ) {
			if ( is_string( $action ) ) {
				$actions[] = $action;
			}
		}

		return new self(
			$row['user'],
			is_int( $row['userid'] ?? null ) ? $row['userid'] : 0,
			is_string( $row['by'] ?? null ) ? $row['by'] : '',
			$row['timestamp'],
			$row['expiry'],
			is_string( $row['reason'] ?? null ) ? $row['reason'] : '',
			self::flag( $row, 'nocreate' ),
			self::flag( $row, 'autoblock' ),
			self::flag( $row, 'noemail' ),
			self::flag( $row, 'allowusertalk' ),
			self::flag( $row, 'anononly' ),
			self::flag( $row, 'hidden' ),
			self::flag( $row, 'partial' ),
			$pages,
			$namespaces,
			$actions
		);
	}

	/** @param array<string, mixed> $row */
	private static function flag( array $row, string $name ): bool {
		return ( $row[$name] ?? false ) !== false;
	}
}
