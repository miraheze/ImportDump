<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Hooks;

interface RequestImportGroupGrantableHook {

	/**
	 * Lets a wiki say that a group must not be given to the account of an imported user, after the checks of
	 * the extension have said that it can be. A group that the extension does not allow cannot be allowed here.
	 *
	 * @param string $group The name of the group, which is the same on the imported wiki and here.
	 * @param bool &$grantable Set this to false to refuse the group.
	 * @return void This hook must not abort, it must return no value.
	 */
	public function onRequestImportGroupGrantable( string $group, bool &$grantable ): void;
}
