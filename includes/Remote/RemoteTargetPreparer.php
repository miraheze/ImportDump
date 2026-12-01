<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\NamespaceInfo;
use Miraheze\RequestImport\Hooks\HookRunner;
use function array_values;

/** Gets the wiki that is imported into ready, by asking what it has and having it add what it lacks. */
class RemoteTargetPreparer {

	public function __construct(
		private readonly HookRunner $hookRunner,
		private readonly NamespaceInfo $namespaceInfo,
	) {
	}

	/**
	 * @param array<int, array{name: string, canonical: string, content: bool}> $remoteNamespaces
	 * @return array<int, array{name: string, canonical: string, content: bool}> The ones that this wiki lacks.
	 */
	public function findMissing( array $remoteNamespaces ): array {
		$missing = [];
		foreach ( $remoteNamespaces as $id => $namespace ) {
			// The main namespace, and Special and Media, are on every wiki.
			if ( $id >= 0 && !$this->namespaceInfo->exists( $id ) && $namespace['name'] !== '' ) {
				$missing[$id] = $namespace;
			}
		}

		return $missing;
	}

	/**
	 * @param string $target
	 * @param array<int, array{name: string, canonical: string, content: bool}> $remoteNamespaces
	 * @return int[] The IDs of the namespaces that were added.
	 */
	public function createNamespaces( string $target, array $remoteNamespaces ): array {
		$missing = $this->findMissing( $remoteNamespaces );
		if ( !$missing ) {
			return [];
		}

		$created = [];
		$this->hookRunner->onRequestImportCreateNamespaces( $target, $missing, $created );

		return array_values( $created );
	}

	/** Whether the wiki has only the content that a new one starts with. It is not empty if that is not known. */
	public function isEmpty( string $target ): bool {
		$empty = null;
		$this->hookRunner->onRequestImportIsTargetEmpty( $target, $empty );

		return $empty === true;
	}
}
