<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use RuntimeException;

/**
 * Thrown when a remote wiki cannot be read. The message is for logs, and the kind says what to tell the requester.
 */
final class RemoteWikiException extends RuntimeException {

	/**
	 * @param PreflightProblemKind $kind
	 * @param string $message
	 * @param bool $transient Whether trying again later can work, as for a timeout or a wiki that is busy.
	 * @param ?int $retryAfter How many seconds the wiki asked to wait before trying again.
	 */
	public function __construct(
		public readonly PreflightProblemKind $kind,
		string $message,
		public readonly bool $transient = false,
		public readonly ?int $retryAfter = null,
	) {
		parent::__construct( $message );
	}
}
