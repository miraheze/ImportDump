<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

final readonly class PreflightResult {

	/**
	 * @param ?RemoteWikiInfo $info What the wiki says about itself, or null if it could not be read.
	 * @param list<PreflightProblem> $problems What stops the wiki from being imported.
	 * @param array<string, list<string>> $rights The rights that pages of the wiki need to be imported, each with
	 *  some of those pages. The requester can get these before the import.
	 */
	public function __construct(
		public ?RemoteWikiInfo $info,
		public array $problems,
		public array $rights,
	) {
	}

	public function isOK(): bool {
		return $this->info !== null && $this->problems === [];
	}
}
