<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use RuntimeException;

/** Thrown when an import used the time that a job is given. What was done is kept, so a new job carries on. */
class RemoteTimeLimitReached extends RuntimeException {

	/** @param int $filesDone How many files were done when it stopped, which the new job starts counting from. */
	public function __construct( public readonly int $filesDone = 0 ) {
		parent::__construct( 'The time of the job is used, so the import has to carry on in a new job' );
	}
}
