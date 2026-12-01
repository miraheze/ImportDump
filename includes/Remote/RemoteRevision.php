<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;
use function is_bool;
use function is_string;

/** One edit of a page on the wiki that is imported, with what is needed to make it again. */
final readonly class RemoteRevision {

	/**
	 * @param int $id The ID of the edit on the imported wiki.
	 * @param int $pageId The ID of the page on the imported wiki.
	 * @param int $namespace The namespace ID on the imported wiki.
	 * @param string $title The full title, with its namespace, as the imported wiki writes it.
	 * @param string $timestamp When it was made, as the imported wiki gives it.
	 * @param string $user The name of the user, or empty if the wiki hides it.
	 * @param string $comment
	 * @param bool $minor
	 * @param string $sha1 The hash of the content that the imported wiki gives, or empty if it hides it.
	 * @param list<string> $tags
	 * @param array<string, array{content: string, model: string, format: string}> $slots By slot role.
	 * @param int $deleted Which parts of the edit the imported wiki hides, as the bits of a revision's
	 *  visibility, which are 1 for the text, 2 for the summary, 4 for the user and 8 if it is suppressed.
	 */
	public function __construct(
		public int $id,
		public int $pageId,
		public int $namespace,
		public string $title,
		public string $timestamp,
		public string $user,
		public string $comment,
		public bool $minor,
		public string $sha1,
		public array $tags,
		public array $slots,
		public int $deleted,
	) {
	}

	/**
	 * @param array<string, mixed> $page A page of an answer of list=allrevisions.
	 * @param array<string, mixed> $revision One of the revisions of that page.
	 * @return ?self Null if the edit cannot be made again, which is when it has no page or time. An edit with
	 *  hidden text is made with no text, and stays hidden as it is on the imported wiki.
	 */
	public static function newFromApi( array $page, array $revision ): ?self {
		$slots = [];
		if ( is_array( $revision['slots'] ?? null ) ) {
			foreach ( $revision['slots'] as $role => $slot ) {
				if ( is_array( $slot ) && is_string( $slot['content'] ?? null ) ) {
					$slots[(string)$role] = [
						'content' => $slot['content'],
						'model' => (string)( $slot['contentmodel'] ?? '' ),
						'format' => (string)( $slot['contentformat'] ?? '' ),
					];
				}
			}
		} elseif ( is_string( $revision['content'] ?? null ) ) {
			// Wikis from before slots give the text of the edit on the edit itself.
			$slots['main'] = [
				'content' => $revision['content'],
				'model' => (string)( $revision['contentmodel'] ?? '' ),
				'format' => (string)( $revision['contentformat'] ?? '' ),
			];
		}

		$deleted = 0;
		if ( ( $revision['texthidden'] ?? false ) === true || !isset( $slots['main'] ) ) {
			$deleted |= 1;
			if ( !isset( $slots['main'] ) ) {
				$slots['main'] = [ 'content' => '', 'model' => '', 'format' => '' ];
			}
		}

		if ( ( $revision['commenthidden'] ?? false ) === true ) {
			$deleted |= 2;
		}

		if ( ( $revision['userhidden'] ?? false ) === true ) {
			$deleted |= 4;
		}

		if ( ( $revision['suppressed'] ?? false ) === true ) {
			$deleted |= 8;
		}

		if (
			!isset( $revision['revid'] ) ||
			!isset( $revision['timestamp'] ) ||
			!isset( $page['pageid'] ) ||
			!isset( $page['title'] )
		) {
			return null;
		}

		$tags = [];
		if ( is_array( $revision['tags'] ?? null ) ) {
			foreach ( $revision['tags'] as $tag ) {
				if ( is_string( $tag ) && $tag !== '' ) {
					$tags[] = $tag;
				}
			}
		}

		return new self(
			(int)$revision['revid'],
			(int)$page['pageid'],
			(int)( $page['ns'] ?? 0 ),
			(string)$page['title'],
			(string)$revision['timestamp'],
			( $revision['userhidden'] ?? false ) === true ? '' : (string)( $revision['user'] ?? '' ),
			( $revision['commenthidden'] ?? false ) === true ? '' : (string)( $revision['comment'] ?? '' ),
			is_bool( $revision['minor'] ?? null ) && $revision['minor'],
			( $revision['sha1hidden'] ?? false ) === true ? '' : (string)( $revision['sha1'] ?? '' ),
			$tags,
			$slots,
			$deleted
		);
	}
}
