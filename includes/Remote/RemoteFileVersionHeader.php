<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What a wiki says of a version of a file, without the file, which is enough to compare it with this wiki. */
final readonly class RemoteFileVersionHeader {

	/**
	 * @param string $name The name of the file, without its namespace.
	 * @param int $pageId The ID of the page of the file on the imported wiki.
	 * @param string $timestamp When the version was uploaded, as the wiki writes a time.
	 * @param string $sha1 The hash of the file, or empty if the wiki did not give it.
	 * @param int $size The size of the file in bytes, or 0 if the wiki did not give it.
	 * @param bool $old Whether the version is an older one, which is not the current one of its file.
	 */
	public function __construct(
		public string $name,
		public int $pageId,
		public string $timestamp,
		public string $sha1,
		public int $size,
		public bool $old,
	) {
	}
}
