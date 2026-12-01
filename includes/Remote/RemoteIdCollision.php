<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use RuntimeException;

/** An ID of the imported wiki that cannot be kept, as this wiki uses it for something else already. */
class RemoteIdCollision extends RuntimeException {

	public function __construct( string $what, int $id ) {
		parent::__construct(
			"The $what ID $id of the imported wiki is already used here, so the IDs cannot be kept. " .
			'Import into a wiki that has nothing but its default content, or leave out keeping the IDs.'
		);
	}
}
