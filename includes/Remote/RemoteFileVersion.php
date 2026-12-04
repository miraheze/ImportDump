<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_int;
use function is_string;

/** One version of a file of the wiki that is imported, which is the current one or an older one. */
final readonly class RemoteFileVersion {

	/**
	 * @param string $name The name of the file, without its namespace.
	 * @param string $url Where the file can be downloaded.
	 * @param string $timestamp When this version was uploaded, as the imported wiki gives it.
	 * @param string $user The name of the user, or empty if the wiki hides it.
	 * @param string $comment
	 * @param int $size The size in bytes.
	 * @param string $sha1 The hexadecimal hash of the file, or empty if the wiki does not give it.
	 * @param string $mime The type of the file, or empty if the wiki does not give it.
	 * @param string $mediaType What kind of media the file is, such as VIDEO, or empty if the wiki does not say.
	 */
	public function __construct(
		public string $name,
		public string $url,
		public string $timestamp,
		public string $user,
		public string $comment,
		public int $size,
		public string $sha1,
		public string $mime,
		public string $mediaType,
	) {
	}

	/**
	 * @param string $name
	 * @param array<string, mixed> $info One of the versions in the imageinfo of a file.
	 * @return ?self Null if the version cannot be downloaded, which is when the wiki hides it.
	 */
	public static function newFromApi( string $name, array $info ): ?self {
		if (
			( $info['filehidden'] ?? false ) === true ||
			!is_string( $info['url'] ?? null ) ||
			$info['url'] === '' ||
			!is_string( $info['timestamp'] ?? null )
		) {
			return null;
		}

		return new self(
			$name,
			$info['url'],
			$info['timestamp'],
			( $info['userhidden'] ?? false ) === true ? '' : (string)( $info['user'] ?? '' ),
			( $info['commenthidden'] ?? false ) === true ? '' : (string)( $info['comment'] ?? '' ),
			is_int( $info['size'] ?? null ) ? $info['size'] : 0,
			(string)( $info['sha1'] ?? '' ),
			(string)( $info['mime'] ?? '' ),
			(string)( $info['mediatype'] ?? '' )
		);
	}
}
