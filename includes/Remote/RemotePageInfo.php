<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_string;

/** What a wiki that is imported says about one page, or about a title that has no page. */
final readonly class RemotePageInfo {

	/**
	 * @param bool $exists Whether the page exists.
	 * @param int $pageId The ID of the page, or 0 if there is none.
	 * @param int $namespace The namespace ID.
	 * @param string $title The full title, as the wiki writes it, or empty if the wiki did not give one.
	 * @param ?RemoteProtection $protection What restricts the page or the title, or null if nothing does.
	 */
	public function __construct(
		public bool $exists,
		public int $pageId,
		public int $namespace,
		public string $title,
		public ?RemoteProtection $protection,
	) {
	}

	/**
	 * @param array<string, mixed> $page A page of an answer with prop=info and inprop=protection.
	 * @return ?self Null if the answer is not about a page, as when the title is not valid.
	 */
	public static function newFromApi( array $page ): ?self {
		if ( isset( $page['invalid'] ) ) {
			return null;
		}

		$title = is_string( $page['title'] ?? null ) ? $page['title'] : '';
		$missing = ( $page['missing'] ?? false ) !== false;
		if ( $missing ) {
			return new self(
				false,
				(int)( $page['pageid'] ?? 0 ),
				(int)( $page['ns'] ?? 0 ),
				$title,
				$title === '' ? null : RemoteProtection::newFromMissingPage( $page )
			);
		}

		if ( $title === '' || !isset( $page['pageid'] ) ) {
			return null;
		}

		return new self(
			true,
			(int)$page['pageid'],
			(int)( $page['ns'] ?? 0 ),
			$title,
			RemoteProtection::newFromPage( $page )
		);
	}
}
