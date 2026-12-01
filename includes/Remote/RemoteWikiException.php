<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use RuntimeException;

/**
 * Thrown when a remote wiki cannot be read. The message is for logs, and the kind says what to tell the requester.
 */
final class RemoteWikiException extends RuntimeException {

	public function __construct(
		public readonly PreflightProblemKind $kind,
		string $message,
	) {
		parent::__construct( $message );
	}
}
