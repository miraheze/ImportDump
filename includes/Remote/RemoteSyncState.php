<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function is_string;
use function wfTimestamp;

/**
 * Remembers how far each part of a wiki was read into a target wiki, so that importing it again
 * only has to read what is newer. See RemoteIdMap for what makes the part that is read again safe.
 */
class RemoteSyncState {

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
	) {
	}

	/** @return ?string The time of the newest thing that was read, or null if the part was never imported. */
	public function get( string $source, string $target, RemoteSyncKind $kind ): ?string {
		$dbr = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN );
		$value = $dbr->newSelectQueryBuilder()
			->select( 'sync_timestamp' )
			->from( 'import_remote_sync' )
			->where( [
				'sync_source' => $source,
				'sync_target' => $target,
				'sync_kind' => $kind->value,
			] )
			->caller( __METHOD__ )
			->fetchField();

		if ( !is_string( $value ) ) {
			return null;
		}

		$timestamp = wfTimestamp( TimestampFormat::MW, $value );
		return $timestamp === false ? null : $timestamp;
	}

	/** Remembers how far a part was read. */
	public function set( string $source, string $target, RemoteSyncKind $kind, string $timestamp ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$dbw->newReplaceQueryBuilder()
			->replaceInto( 'import_remote_sync' )
			->uniqueIndexFields( [ 'sync_source', 'sync_target', 'sync_kind' ] )
			->row( [
				'sync_source' => $source,
				'sync_target' => $target,
				'sync_kind' => $kind->value,
				'sync_timestamp' => $dbw->timestamp( $timestamp ),
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/** Whether a request emptied the wiki that it imports into already. */
	public function isCleared( int $requestId, string $target ): bool {
		return $this->get( "request-$requestId", $target, RemoteSyncKind::Cleared ) !== null;
	}

	/** Remembers that a request emptied the wiki that it imports into. */
	public function markCleared( int $requestId, string $target ): void {
		$this->set( "request-$requestId", $target, RemoteSyncKind::Cleared, wfTimestamp( TimestampFormat::MW ) );
	}

	/** Forgets how far any wiki was read into a target wiki. */
	public function clearTarget( string $target ): void {
		$this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN )
			->newDeleteQueryBuilder()
			->deleteFrom( 'import_remote_sync' )
			->where( [ 'sync_target' => $target ] )
			->caller( __METHOD__ )
			->execute();
	}

	/** Forgets how far a wiki was read, for importing it from scratch. */
	public function clear( string $source, string $target ): void {
		$this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN )
			->newDeleteQueryBuilder()
			->deleteFrom( 'import_remote_sync' )
			->where( [ 'sync_source' => $source, 'sync_target' => $target ] )
			->caller( __METHOD__ )
			->execute();
	}
}
