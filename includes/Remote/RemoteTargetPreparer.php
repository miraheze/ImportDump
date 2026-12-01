<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\NamespaceInfo;
use Miraheze\RequestImport\Hooks\HookRunner;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IMaintainableDatabase;
use function array_values;

/** Gets the wiki that is imported into ready, by asking what it has and having it add what it lacks. */
class RemoteTargetPreparer {

	/** The tables that hold the IDs that are kept, and the content that comes with them. */
	private const array CHECKED_TABLES = [
		'page',
		'revision',
		'archive',
		'logging',
		'abuse_filter',
		'image',
		'filearchive',
	];

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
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

	/**
	 * The tables of the wiki that have rows, which would use IDs that an import keeps, or be left behind as what
	 * does not belong to it.
	 *
	 * @return list<string>
	 */
	public function findConflicts( string $target ): array {
		$dbr = $this->connectionProvider->getPrimaryDatabase( $target );
		'@phan-var IMaintainableDatabase $dbr';

		$found = [];
		foreach ( self::CHECKED_TABLES as $table ) {
			if ( !$dbr->tableExists( $table, __METHOD__ ) ) {
				continue;
			}

			$row = $dbr->newSelectQueryBuilder()
				->select( '1' )
				->from( $table )
				->limit( 1 )
				->caller( __METHOD__ )
				->fetchField();

			if ( $row !== false ) {
				$found[] = $table;
			}
		}

		return $found;
	}

	/** Whether the wiki has none of the content that an import adds, so that nothing can use the same ID. */
	public function isEmpty( string $target ): bool {
		return $this->findConflicts( $target ) === [];
	}
}
