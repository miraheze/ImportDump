<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Hooks;

interface RequestImportIsTargetEmptyHook {

	/**
	 * Reports whether the wiki that is imported into only has the content that a new wiki starts with.
	 * The IDs of pages, edits and log entries are only kept from the imported wiki if it does, as they
	 * would otherwise be taken already. This can be called on any wiki, not only the target.
	 *
	 * @param string $target The database name of the target wiki.
	 * @param ?bool &$empty True if the wiki has nothing but its default content. Leave it as null
	 *  if it is not known, which is treated as not empty.
	 * @return void This hook must not abort, it must return no value.
	 */
	public function onRequestImportIsTargetEmpty( string $target, ?bool &$empty ): void;
}
