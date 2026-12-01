<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** What a request of a wiki from its address knows about that wiki, as it was when the request was made. */
final readonly class RemoteRequest {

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
	) {
	}
}
