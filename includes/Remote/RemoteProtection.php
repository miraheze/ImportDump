<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;
use function is_string;

/** What restricts a page of the wiki that is imported, or a title that cannot be created. */
final readonly class RemoteProtection {

	/**
	 * @param int $namespace The namespace ID on the imported wiki.
	 * @param string $title The full title, with its namespace, as the imported wiki writes it.
	 * @param bool $exists Whether the page exists, which makes it a restriction of the page and not of the title.
	 * @param array<string, array{level: string, expiry: string}> $restrictions By the kind of action that is
	 *  restricted. The expiry is "infinity" or a time as the imported wiki writes it.
	 * @param bool $cascade Whether the pages that the page includes are restricted as well.
	 * @param string $timestamp When the title was restricted, or empty if the imported wiki does not say.
	 * @param string $reason Why the title was restricted, which only titles have.
	 * @param int $pageId The ID of the page on the imported wiki, or 0 for a title that has no page.
	 */
	public function __construct(
		public int $namespace,
		public string $title,
		public bool $exists,
		public array $restrictions,
		public bool $cascade,
		public string $timestamp,
		public string $reason,
		public int $pageId,
	) {
	}

	/**
	 * @param array<string, mixed> $page A page of an answer with prop=info and inprop=protection.
	 * @return ?self Null if the page has nothing that is its own, as the restrictions that a page has because
	 *  another page includes it are not its own.
	 */
	public static function newFromPage( array $page ): ?self {
		if ( !is_string( $page['title'] ?? null ) || !is_array( $page['protection'] ?? null ) ) {
			return null;
		}

		$restrictions = [];
		$cascade = false;
		foreach ( $page['protection'] as $entry ) {
			if (
				!is_array( $entry ) ||
				isset( $entry['source'] ) ||
				!is_string( $entry['type'] ?? null ) ||
				!is_string( $entry['level'] ?? null ) ||
				$entry['level'] === ''
			) {
				continue;
			}

			$restrictions[$entry['type']] = [
				'level' => $entry['level'],
				'expiry' => (string)( $entry['expiry'] ?? 'infinity' ),
			];

			if ( $entry['type'] === 'edit' && ( $entry['cascade'] ?? false ) !== false ) {
				$cascade = true;
			}
		}

		if ( !$restrictions ) {
			return null;
		}

		return new self(
			(int)( $page['ns'] ?? 0 ),
			$page['title'],
			true,
			$restrictions,
			$cascade,
			'',
			'',
			(int)( $page['pageid'] ?? 0 )
		);
	}

	/**
	 * @param array<string, mixed> $page A page of an answer with prop=info and inprop=protection, that is missing.
	 * @return ?self Null if the title cannot be created by everyone.
	 */
	public static function newFromMissingPage( array $page ): ?self {
		$protection = self::newFromPage( $page );
		$create = $protection?->restrictions['create'] ?? null;
		if ( $protection === null || $create === null ) {
			return null;
		}

		return new self(
			$protection->namespace,
			$protection->title,
			false,
			[ 'create' => $create ],
			false,
			'',
			'',
			0
		);
	}

	/**
	 * @param array<string, mixed> $row A row of an answer of list=protectedtitles.
	 * @return ?self Null if the row cannot be read.
	 */
	public static function newFromTitle( array $row ): ?self {
		if ( !is_string( $row['title'] ?? null ) || !is_string( $row['level'] ?? null ) || $row['level'] === '' ) {
			return null;
		}

		return new self(
			(int)( $row['ns'] ?? 0 ),
			$row['title'],
			false,
			[ 'create' => [ 'level' => $row['level'], 'expiry' => (string)( $row['expiry'] ?? 'infinity' ) ] ],
			false,
			(string)( $row['timestamp'] ?? '' ),
			( $row['commenthidden'] ?? false ) === true ? '' : (string)( $row['comment'] ?? '' ),
			0
		);
	}
}
