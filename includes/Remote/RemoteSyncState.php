<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Logger\LoggerFactory;
use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\DBQueryError;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Timestamp\TimestampFormat;
use function is_string;
use function time;
use function wfTimestamp;

/**
 * Remembers how far each part of a wiki was read into a target wiki, so that importing it again
 * only has to read what is newer. See RemoteIdMap for what makes the part that is read again safe.
 */
class RemoteSyncState {

	/** The seconds that writes are left out for after one failed. */
	private const int PAUSE = 300;

	/** The time until which writes are left out, as a Unix time, or 0 if they are not. */
	private int $pausedUntil = 0;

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

	/**
	 * Remembers how far a part was read. This only saves work the next time, as what is read again is
	 * skipped, so a row that cannot be written is given up on instead of failing an import that went well.
	 *
	 * The write is its own section that can be cancelled. A query that fails, such as one that waited too long
	 * for a lock, leaves the transaction of the import unusable unless that section is rolled back, and the
	 * write is not tried for a while after, as each try would wait for the lock again.
	 */
	public function set( string $source, string $target, RemoteSyncKind $kind, string $timestamp ): void {
		if ( $this->pausedUntil > time() ) {
			return;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$fname = __METHOD__;

		$dbw->startAtomic( $fname, IDatabase::ATOMIC_CANCELABLE );
		try {
			$dbw->newReplaceQueryBuilder()
				->replaceInto( 'import_remote_sync' )
				->uniqueIndexFields( [ 'sync_source', 'sync_target', 'sync_kind' ] )
				->row( [
					'sync_source' => $source,
					'sync_target' => $target,
					'sync_kind' => $kind->value,
					'sync_timestamp' => $dbw->timestamp( $timestamp ),
				] )
				->caller( $fname )
				->execute();
		} catch ( DBQueryError $e ) {
			$dbw->cancelAtomic( $fname );
			$this->pausedUntil = time() + self::PAUSE;

			LoggerFactory::getInstance( 'RequestImport' )->warning(
				'Could not remember how far {kind} of {source} was read: {error}',
				[
					'kind' => $kind->value,
					'source' => $source,
					'error' => $e->getMessage(),
				]
			);
			return;
		}

		$dbw->endAtomic( $fname );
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
