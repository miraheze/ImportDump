<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Hooks;

use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;

interface RequestImportStatusUpdateHook {

	/**
	 * Called after the status of an import request has been changed.
	 * This may run inside a database transaction. Defer any external work.
	 *
	 * @param RequestManager $requestManager
	 * @param RequestStatus $newStatus The new status.
	 * @param RequestStatus $oldStatus The previous status.
	 * @return void This hook must not abort, it must return no value.
	 */
	public function onRequestImportStatusUpdate(
		RequestManager $requestManager,
		RequestStatus $newStatus,
		RequestStatus $oldStatus
	): void;
}
