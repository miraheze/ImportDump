<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Logging\LogPage;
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
	 * @param array<array-key, mixed> $params What the imported wiki says about the action.
	 * @param list<string> $tags
	 * @param int $deleted What of the line the imported wiki hides, as the bits of the visibility of a log line.
	 * @param ?int $page The ID that the page had when it was logged, if the wiki says.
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
		public int $deleted,
		public ?int $page,
	) {
	}

	/**
	 * @param array<string, mixed> $event One of the lines of an answer of list=logevents.
	 * @return ?self Null if the line cannot be made again, which is when the wiki hides what it did.
	 */
	public static function newFromApi( array $event ): ?self {
		if (
			!isset( $event['logid'] ) ||
			!isset( $event['type'] ) ||
			!isset( $event['action'] ) ||
			!isset( $event['timestamp'] )
		) {
			return null;
		}

		$deleted = 0;
		foreach ( [
			'actionhidden' => LogPage::DELETED_ACTION,
			'commenthidden' => LogPage::DELETED_COMMENT,
			'userhidden' => LogPage::DELETED_USER,
			'suppressed' => LogPage::DELETED_RESTRICTED,
		] as $name => $bit ) {
			if ( isset( $event[$name] ) ) {
				$deleted |= $bit;
			}
		}

		$type = (string)$event['type'];
		$params = $event['params'] ?? $event[$type] ?? [];
		if ( !is_array( $params ) ) {
			$params = [];
		}

		// A wiki that is old gives the parameters as lines of text with numbers as their names.
		$lines = [];
		for ( $index = 0; isset( $event[(string)$index] ); $index++ ) {
			$lines[] = (string)$event[(string)$index];
		}

		if ( !$params && $lines ) {
			$params = $lines;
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
			(string)( $event['title'] ?? '' ),
			(string)$event['timestamp'],
			(string)( $event['user'] ?? '' ),
			(string)( $event['comment'] ?? '' ),
			$params,
			$tags,
			$deleted,
			isset( $event['logpage'] ) ? (int)$event['logpage'] : null
		);
	}
}
