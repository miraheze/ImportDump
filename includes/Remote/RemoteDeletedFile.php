<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function explode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function serialize;
use function strtoupper;

/** One version of a file of the wiki that is imported that was deleted, and can be restored there. */
final readonly class RemoteDeletedFile {

	/** The types of media that the wiki knows, which a version that has another one is not given. */
	private const array MEDIA_TYPES = [
		'UNKNOWN',
		'BITMAP',
		'DRAWING',
		'AUDIO',
		'VIDEO',
		'MULTIMEDIA',
		'OFFICE',
		'TEXT',
		'EXECUTABLE',
		'ARCHIVE',
		'3D',
	];

	/**
	 * @param string $name The name of the file, without its namespace.
	 * @param string $timestamp When this version was uploaded, as the imported wiki gives it.
	 * @param string $user The name of the user, or empty if the wiki hides it.
	 * @param string $comment
	 * @param int $size The size in bytes.
	 * @param int $width
	 * @param int $height
	 * @param int $bitDepth
	 * @param string $majorMime The first part of the type of the file.
	 * @param string $minorMime The second part of the type of the file.
	 * @param string $mediaType What kind of media the file is, or empty if the wiki does not say.
	 * @param string $sha1 The hexadecimal hash of the file.
	 * @param string $metadata What the wiki says of the file, as it is kept in the table, or empty if it says none.
	 * @param int $deleted Which parts of the version the imported wiki hides, as the bits of the visibility of
	 *  a file, which are 2 for the summary and 4 for the user.
	 */
	public function __construct(
		public string $name,
		public string $timestamp,
		public string $user,
		public string $comment,
		public int $size,
		public int $width,
		public int $height,
		public int $bitDepth,
		public string $majorMime,
		public string $minorMime,
		public string $mediaType,
		public string $sha1,
		public string $metadata,
		public int $deleted,
	) {
	}

	/**
	 * @param array<string, mixed> $entry One of the files of an answer of list=filearchive.
	 * @return ?self Null if the version cannot be read, as when the wiki hides the file, which leaves nothing of
	 *  it to keep.
	 */
	public static function newFromApi( array $entry ): ?self {
		if (
			!is_string( $entry['name'] ?? null ) ||
			$entry['name'] === '' ||
			!is_string( $entry['timestamp'] ?? null ) ||
			!is_int( $entry['size'] ?? null ) ||
			!is_string( $entry['sha1'] ?? null ) ||
			$entry['sha1'] === '' ||
			( $entry['filehidden'] ?? false ) === true
		) {
			return null;
		}

		$userHidden = ( $entry['userhidden'] ?? false ) === true;
		$commentHidden = ( $entry['commenthidden'] ?? false ) === true;
		$mime = explode( '/', is_string( $entry['mime'] ?? null ) ? $entry['mime'] : '', 2 );
		$mediaType = strtoupper( (string)( $entry['mediatype'] ?? '' ) );

		return new self(
			$entry['name'],
			$entry['timestamp'],
			$userHidden ? '' : (string)( $entry['user'] ?? '' ),
			$commentHidden ? '' : (string)( $entry['description'] ?? '' ),
			$entry['size'],
			(int)( $entry['width'] ?? 0 ),
			(int)( $entry['height'] ?? 0 ),
			(int)( $entry['bitdepth'] ?? 0 ),
			$mime[0] !== '' && isset( $mime[1] ) ? $mime[0] : 'unknown',
			isset( $mime[1] ) && $mime[1] !== '' ? $mime[1] : 'unknown',
			in_array( $mediaType, self::MEDIA_TYPES, true ) ? $mediaType : '',
			$entry['sha1'],
			is_array( $entry['metadata'] ?? null ) ? serialize( $entry['metadata'] ) : '',
			( $commentHidden ? 2 : 0 ) | ( $userHidden ? 4 : 0 )
		);
	}
}
