<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use RuntimeException;

/** Thrown when namespaces were added to the wiki, which has to be started again to know about them. */
class RemoteNamespacesCreated extends RuntimeException {

	/** @param int[] $ids The IDs of the namespaces that were added. */
	public function __construct( public readonly array $ids ) {
		parent::__construct( 'Namespaces were created, so the import has to start again to use them' );
	}
}
