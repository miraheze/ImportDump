<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\IConnectionProvider;
use function array_chunk;
use function array_map;
use function count;
use function intdiv;
use function intval;
use function max;

/**
 * Remembers which ID on the target wiki each ID on an imported wiki became, so that a wiki that is
 * imported again can be brought up to date without importing what it already has twice.
 */
class RemoteIdMap {

	/** How many IDs are written or looked up in one query. */
	private const int BATCH_SIZE = 500;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
	) {
	}

	/**
	 * @param string $source The address of the API of the imported wiki.
	 * @param string $target The database name of the target wiki.
	 * @param RemoteIdType $type
	 * @param array<int, int> $pairs The IDs on the target wiki, by the ID on the imported wiki.
	 */
	public function setMany( string $source, string $target, RemoteIdType $type, array $pairs ): void {
		if ( !$pairs ) {
			return;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		foreach ( array_chunk( $pairs, self::BATCH_SIZE, true ) as $batch ) {
			$rows = [];
			foreach ( $batch as $remoteId => $localId ) {
				$rows[] = [
					'map_source' => $source,
					'map_target' => $target,
					'map_type' => $type->value,
					'map_remote_id' => $remoteId,
					'map_local_id' => $localId,
				];
			}

			$dbw->newReplaceQueryBuilder()
				->replaceInto( 'import_remote_map' )
				->uniqueIndexFields( [ 'map_source', 'map_target', 'map_type', 'map_remote_id' ] )
				->rows( $rows )
				->caller( __METHOD__ )
				->execute();
		}
	}

	/**
	 * @param string $source
	 * @param string $target
	 * @param RemoteIdType $type
	 * @param list<int> $remoteIds
	 * @return array<int, int> The IDs on the target wiki, by the ID on the imported wiki. IDs that
	 *  were not imported are left out.
	 */
	public function getMany( string $source, string $target, RemoteIdType $type, array $remoteIds ): array {
		$dbr = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN );

		$ids = [];
		foreach ( array_chunk( $remoteIds, self::BATCH_SIZE ) as $batch ) {
			$result = $dbr->newSelectQueryBuilder()
				->select( [ 'map_remote_id', 'map_local_id' ] )
				->from( 'import_remote_map' )
				->where( [
					'map_source' => $source,
					'map_target' => $target,
					'map_type' => $type->value,
					'map_remote_id' => $batch,
				] )
				->caller( __METHOD__ )
				->fetchResultSet();

			foreach ( $result as $row ) {
				$ids[(int)$row->map_remote_id] = (int)$row->map_local_id;
			}
		}

		return $ids;
	}

	/** How many IDs of a kind were imported from a wiki into a target wiki. */
	public function count( string $source, string $target, RemoteIdType $type ): int {
		return (int)$this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN )
			->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'import_remote_map' )
			->where( [ 'map_source' => $source, 'map_target' => $target, 'map_type' => $type->value ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/**
	 * @param ?string $source The wiki that it was imported from, or null for any wiki.
	 * @return list<int> The IDs on the target wiki of everything of a kind that was imported into it.
	 */
	public function getAllLocalIds( ?string $source, string $target, RemoteIdType $type ): array {
		$where = [ 'map_target' => $target, 'map_type' => $type->value ];
		if ( $source !== null ) {
			$where['map_source'] = $source;
		}

		$ids = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN )
			->newSelectQueryBuilder()
			->select( 'map_local_id' )
			->from( 'import_remote_map' )
			->where( $where )
			->caller( __METHOD__ )
			->fetchFieldValues();

		return array_map( intval( ... ), $ids );
	}

	/**
	 * @return array<int, int> The IDs on the target wiki of everything of a kind that was imported from a wiki, by
	 *  the IDs that they have there.
	 */
	public function getAllPairs( string $source, string $target, RemoteIdType $type ): array {
		$rows = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN )
			->newSelectQueryBuilder()
			->select( [ 'map_remote_id', 'map_local_id' ] )
			->from( 'import_remote_map' )
			->where( [ 'map_source' => $source, 'map_target' => $target, 'map_type' => $type->value ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$pairs = [];
		foreach ( $rows as $row ) {
			$pairs[(int)$row->map_remote_id] = (int)$row->map_local_id;
		}

		return $pairs;
	}

	/**
	 * Finds where an account on the target wiki came from.
	 *
	 * @return ?array{source: string, remoteId: int} Null if the account was not made for an imported user.
	 */
	public function findSource( string $target, RemoteIdType $type, int $localId ): ?array {
		$row = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN )
			->newSelectQueryBuilder()
			->select( [ 'map_source', 'map_remote_id' ] )
			->from( 'import_remote_map' )
			->where( [ 'map_target' => $target, 'map_type' => $type->value, 'map_local_id' => $localId ] )
			->caller( __METHOD__ )
			->fetchRow();

		return $row ? [ 'source' => (string)$row->map_source, 'remoteId' => (int)$row->map_remote_id ] : null;
	}

	/**
	 * Picks IDs that are spread over all of those that were imported, which gives the same ones each time.
	 *
	 * @return array<int, int> The IDs on the target wiki, by the ID on the imported wiki.
	 */
	public function sample( string $source, string $target, RemoteIdType $type, int $size ): array {
		$total = $this->count( $source, $target, $type );
		$step = max( 1, intdiv( $total, max( 1, $size ) ) );
		$dbr = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN );

		$ids = [];
		for ( $offset = 0; $offset < $total && count( $ids ) < $size; $offset += $step ) {
			$row = $dbr->newSelectQueryBuilder()
				->select( [ 'map_remote_id', 'map_local_id' ] )
				->from( 'import_remote_map' )
				->where( [ 'map_source' => $source, 'map_target' => $target, 'map_type' => $type->value ] )
				->orderBy( 'map_remote_id' )
				->offset( $offset )
				->limit( 1 )
				->caller( __METHOD__ )
				->fetchRow();

			if ( $row ) {
				$ids[(int)$row->map_remote_id] = (int)$row->map_local_id;
			}
		}

		return $ids;
	}

	/**
	 * @param string $source
	 * @param string $target
	 * @param RemoteIdType $type
	 * @param list<int> $localIds
	 * @return array<int, int> The IDs on the imported wiki, by the ID on the target wiki. IDs that were not
	 *  imported are left out.
	 */
	public function getRemoteIds( string $source, string $target, RemoteIdType $type, array $localIds ): array {
		$dbr = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN );

		$ids = [];
		foreach ( array_chunk( $localIds, self::BATCH_SIZE ) as $batch ) {
			$result = $dbr->newSelectQueryBuilder()
				->select( [ 'map_remote_id', 'map_local_id' ] )
				->from( 'import_remote_map' )
				->where( [
					'map_source' => $source,
					'map_target' => $target,
					'map_type' => $type->value,
					'map_local_id' => $batch,
				] )
				->caller( __METHOD__ )
				->fetchResultSet();

			foreach ( $result as $row ) {
				$ids[(int)$row->map_local_id] = (int)$row->map_remote_id;
			}
		}

		return $ids;
	}

	/**
	 * Forgets IDs, as what they stood for is not what it was any more.
	 *
	 * @param string $source
	 * @param string $target
	 * @param RemoteIdType $type
	 * @param list<int> $remoteIds The IDs on the imported wiki.
	 */
	public function forget( string $source, string $target, RemoteIdType $type, array $remoteIds ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		foreach ( array_chunk( $remoteIds, self::BATCH_SIZE ) as $batch ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'import_remote_map' )
				->where( [
					'map_source' => $source,
					'map_target' => $target,
					'map_type' => $type->value,
					'map_remote_id' => $batch,
				] )
				->caller( __METHOD__ )
				->execute();
		}
	}

	public function get( string $source, string $target, RemoteIdType $type, int $remoteId ): ?int {
		return $this->getMany( $source, $target, $type, [ $remoteId ] )[$remoteId] ?? null;
	}

	/**
	 * Forgets everything that was imported into a target wiki, from any wiki. The accounts that were made for
	 * users stay, as they are not emptied with the wiki and may have been taken over.
	 */
	public function clearTarget( string $target ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'import_remote_map' )
			->where( [ 'map_target' => $target ] )
			->andWhere( $dbw->expr( 'map_type', '!=', RemoteIdType::User->value ) )
			->caller( __METHOD__ )
			->execute();
	}

	/**
	 * Forgets everything that was imported from a wiki into a target wiki, for importing it from scratch, except
	 * for the accounts that were made for users.
	 */
	public function clear( string $source, string $target ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'import_remote_map' )
			->where( [ 'map_source' => $source, 'map_target' => $target ] )
			->andWhere( $dbw->expr( 'map_type', '!=', RemoteIdType::User->value ) )
			->caller( __METHOD__ )
			->execute();
	}
}
