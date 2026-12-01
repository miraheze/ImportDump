<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Logger\LoggerFactory;
use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\DBQueryError;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function is_string;
use function usleep;
use function wfTimestamp;

/**
 * Remembers how far each part of a wiki was read into a target wiki, so that importing it again
 * only has to read what is newer. See RemoteIdMap for what makes the part that is read again safe.
 */
class RemoteSyncState {

	/** How often a write is tried when the row is locked by something else. */
	private const int WRITE_ATTEMPTS = 4;

	/** The microseconds to wait before the first retry, which doubles with each one. */
	private const int RETRY_DELAY = 500_000;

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
	 * skipped, so a row that stays locked is given up on instead of failing an import that went well.
	 */
	public function set( string $source, string $target, RemoteSyncKind $kind, string $timestamp ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$delay = self::RETRY_DELAY;

		for ( $attempt = 1; $attempt <= self::WRITE_ATTEMPTS; $attempt++ ) {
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
					->caller( __METHOD__ )
					->execute();

				return;
			} catch ( DBQueryError $e ) {
				if ( $attempt === self::WRITE_ATTEMPTS ) {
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

				usleep( $delay );
				$delay *= 2;
			}
		}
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
