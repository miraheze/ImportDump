<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What a request of a wiki from its address knows about that wiki, as it was when the request was made. */
final readonly class RemoteRequest {

	/**
	 * @param int $requestId
	 * @param string $apiUrl
	 * @param string $siteName
	 * @param string $licenseUrl
	 * @param string $licenseText
	 * @param int $pages
	 * @param int $revisions
	 * @param int $files
	 * @param RemoteImportOptions $options
	 * @param array<string, list<string>> $rights The rights that pages of the wiki needed to be imported, each with
	 *  some of those pages.
	 */
	public function __construct(
		public int $requestId,
		public string $apiUrl,
		public string $siteName,
		public string $licenseUrl,
		public string $licenseText,
		public int $pages,
		public int $revisions,
		public int $files,
		public RemoteImportOptions $options,
		public array $rights,
	) {
	}
}
