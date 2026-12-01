<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Hooks;

interface RequestImportCreateNamespacesHook {

	/**
	 * Lets the wiki that is imported into add the namespaces that the imported wiki has and it does not,
	 * so that pages can keep the namespace they are in. Called on the target wiki, before pages are read.
	 *
	 * The namespaces are probably not known until the next job, as a wiki loads them when it starts. When
	 * any were created the import stops, and starts again with a new job to find them.
	 *
	 * @param string $target The database name of the target wiki.
	 * @param array<int, array{name: string, canonical: string, content: bool}> $namespaces The namespaces
	 *  that are missing, by their ID. The talk namespaces are among them. Special and Media are not.
	 * @param int[] &$created The IDs of the namespaces that were added. Leave it empty if none were.
	 * @return void This hook must not abort, it must return no value.
	 */
	public function onRequestImportCreateNamespaces(
		string $target,
		array $namespaces,
		array &$created
	): void;
}
