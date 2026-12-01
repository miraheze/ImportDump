<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;
use function is_string;

/** One line of a log of the wiki that is imported. */
final readonly class RemoteLogEntry {

	/**
	 * @param int $id The ID of the line on the imported wiki.
	 * @param string $type
	 * @param string $action
	 * @param int $namespace The namespace ID of the page on the imported wiki.
	 * @param string $title The full title of the page, as the imported wiki writes it.
	 * @param string $timestamp When it was logged, as the imported wiki gives it.
	 * @param string $user The name of the user, or empty if the wiki hides it.
	 * @param string $comment
	 * @param array<string, mixed> $params What the imported wiki says about the action.
	 * @param list<string> $tags
	 */
	public function __construct(
		public int $id,
		public string $type,
		public string $action,
		public int $namespace,
		public string $title,
		public string $timestamp,
		public string $user,
		public string $comment,
		public array $params,
		public array $tags,
	) {
	}

	/**
	 * @param array<string, mixed> $event One of the lines of an answer of list=logevents.
	 * @return ?self Null if the line cannot be made again, which is when the wiki hides what it did.
	 */
	public static function newFromApi( array $event ): ?self {
		if (
			( $event['actionhidden'] ?? false ) === true ||
			!isset( $event['logid'] ) ||
			!isset( $event['type'] ) ||
			!isset( $event['action'] ) ||
			!isset( $event['title'] ) ||
			!isset( $event['timestamp'] )
		) {
			return null;
		}

		$tags = [];
		if ( is_array( $event['tags'] ?? null ) ) {
			foreach ( $event['tags'] as $tag ) {
				if ( is_string( $tag ) && $tag !== '' ) {
					$tags[] = $tag;
				}
			}
		}

		return new self(
			(int)$event['logid'],
			(string)$event['type'],
			(string)$event['action'],
			(int)( $event['ns'] ?? 0 ),
			(string)$event['title'],
			(string)$event['timestamp'],
			( $event['userhidden'] ?? false ) === true ? '' : (string)( $event['user'] ?? '' ),
			( $event['commenthidden'] ?? false ) === true ? '' : (string)( $event['comment'] ?? '' ),
			is_array( $event['params'] ?? null ) ? $event['params'] : [],
			$tags
		);
	}
}
