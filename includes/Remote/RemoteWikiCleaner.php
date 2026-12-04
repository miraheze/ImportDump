<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Miraheze\RequestImport\Request\RequestManager;
use RuntimeException;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IMaintainableDatabase;
use function array_chunk;
use function array_map;
use function strval;
use const NS_FILE;

/**
 * Empties a wiki of what an import adds, so that an import starts from nothing: no ID can be used already and
 * nothing of an earlier import is left behind. The users, their groups and blocks, and the settings are kept.
 */
class RemoteWikiCleaner {

	/** The tables with the pages, edits, logs and what points at them, from the most dependent to the least. */
	public const array TABLES = [
		'change_tag',
		'log_search',
		'recentchanges',
		'logging',
		'ip_changes',
		'slots',
		'content',
		'text',
		'archive',
		'revision',
		'page_restrictions',
		'protected_titles',
		'page_props',
		'redirect',
		'pagelinks',
		'templatelinks',
		'imagelinks',
		'categorylinks',
		'langlinks',
		'iwlinks',
		'externallinks',
		'linktarget',
		'category',
		'watchlist',
		'watchlist_expiry',
		'abuse_filter_log',
		'abuse_filter_history',
		'abuse_filter_action',
		'abuse_filter',
		'interwiki',
		'page',
	];

	/** The tables of the files, which are emptied after the files themselves were removed. */
	private const array FILE_TABLES = [ 'image', 'oldimage', 'filearchive' ];

	/** The column that numbers the rows of each table, which counts on from the highest number. */
	private const array NUMBERS = [
		'abuse_filter' => 'af_id',
		'abuse_filter_history' => 'afh_id',
		'abuse_filter_log' => 'afl_id',
		'archive' => 'ar_id',
		'category' => 'cat_id',
		'comment' => 'comment_id',
		'content' => 'content_id',
		'externallinks' => 'el_id',
		'filearchive' => 'fa_id',
		'linktarget' => 'lt_id',
		'logging' => 'log_id',
		'page' => 'page_id',
		'page_restrictions' => 'pr_id',
		'recentchanges' => 'rc_id',
		'revision' => 'rev_id',
		'text' => 'old_id',
		'watchlist' => 'wl_id',
	];

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteIdMap $idMap,
		private readonly RepoGroup $repoGroup,
		private readonly RemoteSyncState $syncState,
	) {
	}

	/**
	 * @param string $target The wiki that is emptied, which is this one.
	 * @return array<string, int> How many rows each table had, for those that had any.
	 */
	public function clear( string $target ): array {
		$counts = [];

		// The files go first, as removing them is what knows which files there are.
		$this->removeFiles();

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		'@phan-var IMaintainableDatabase $dbw';
		foreach ( [ ...self::TABLES, ...self::FILE_TABLES ] as $table ) {
			if ( !$dbw->tableExists( $table, __METHOD__ ) ) {
				continue;
			}

			$count = (int)$dbw->newSelectQueryBuilder()
				->select( 'COUNT(*)' )
				->from( $table )
				->caller( __METHOD__ )
				->fetchField();

			if ( $count > 0 ) {
				$counts[$table] = $count;
				$dbw->newDeleteQueryBuilder()
					->deleteFrom( $table )
					->where( IDatabase::ALL_ROWS )
					->caller( __METHOD__ )
					->execute();
			}
		}

		$this->removeComments( $dbw, $counts );
		foreach ( self::NUMBERS as $table => $column ) {
			$this->resetNumbering( $dbw, $table, $column );
		}

		$this->resetCounters( $dbw );

		// What is known of earlier imports into this wiki is not true any more.
		$this->idMap->clearTarget( $target );
		$this->syncState->clearTarget( $target );

		return $counts;
	}

	/** Removes the files from the storage, with their old versions, the deleted ones and what was made of them. */
	private function removeFiles(): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		'@phan-var IMaintainableDatabase $dbw';
		if ( !$dbw->tableExists( 'image', __METHOD__ ) ) {
			return;
		}

		$repo = $this->repoGroup->getLocalRepo();
		$performer = User::newSystemUser( RequestManager::EXTENSION_USER, [ 'steal' => true ] );

		$names = $dbw->newSelectQueryBuilder()
			->select( 'img_name' )
			->from( 'image' )
			->caller( __METHOD__ )
			->fetchFieldValues();

		foreach ( $names as $name ) {
			$file = $repo->newFile( Title::makeTitle( NS_FILE, strval( $name ) ) );
			$status = $file->deleteFile( 'Making room for an import', $performer, true );
			if ( !$status->isOK() ) {
				throw new RuntimeException( "The file $name could not be removed" );
			}
		}

		// Deleting a file moves it to the deleted files, which are removed now, with those that were there.
		$keys = array_map( strval( ... ), $dbw->newSelectQueryBuilder()
			->select( 'fa_storage_key' )
			->distinct()
			->from( 'filearchive' )
			->where( $dbw->expr( 'fa_storage_key', '!=', '' ) )
			->caller( __METHOD__ )
			->fetchFieldValues() );

		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'filearchive' )
			->where( IDatabase::ALL_ROWS )
			->caller( __METHOD__ )
			->execute();

		foreach ( array_chunk( $keys, 100 ) as $chunk ) {
			$repo->cleanupDeletedBatch( $chunk );
		}
	}

	/**
	 * Removes the comments of the edits, logs and files that were removed. Those that a block still uses are
	 * kept, as the blocks are not removed.
	 *
	 * @param IMaintainableDatabase $dbw
	 * @param array<string, int> &$counts
	 */
	private function removeComments( IMaintainableDatabase $dbw, array &$counts ): void {
		if ( !$dbw->tableExists( 'comment', __METHOD__ ) ) {
			return;
		}

		$delete = $dbw->newDeleteQueryBuilder()
			->deleteFrom( 'comment' )
			->caller( __METHOD__ );

		if ( $dbw->tableExists( 'block', __METHOD__ ) ) {
			$used = $dbw->newSelectQueryBuilder()
				->select( 'bl_reason_id' )
				->from( 'block' )
				->caller( __METHOD__ )
				->getSQL();
			$delete->where( 'comment_id NOT IN (' . $used . ')' );
		} else {
			$delete->where( IDatabase::ALL_ROWS );
		}

		$delete->execute();
		$counts['comment'] = $dbw->affectedRows();
	}

	/**
	 * Makes a table number its next row from the number after its highest, which is 1 when it is empty, so that
	 * the IDs of what is imported next do not depend on what was on the wiki before.
	 */
	private function resetNumbering( IMaintainableDatabase $dbw, string $table, string $column ): void {
		if ( !$dbw->tableExists( $table, __METHOD__ ) ) {
			return;
		}

		$highest = (int)$dbw->newSelectQueryBuilder()
			->select( "MAX($column)" )
			->from( $table )
			->caller( __METHOD__ )
			->fetchField();
		$next = $highest + 1;
		$name = $dbw->tableName( $table );

		switch ( $dbw->getType() ) {
			case 'mysql':
				$dbw->query( "ALTER TABLE $name AUTO_INCREMENT = $next", __METHOD__ );
				break;
			case 'postgres':
				$sequence = 'pg_get_serial_sequence(' . $dbw->addQuotes( $name ) . ', ' .
					$dbw->addQuotes( $column ) . ')';
				$dbw->query( "SELECT setval($sequence, $next, false)", __METHOD__ );
				break;
			case 'sqlite':
				if ( $dbw->tableExists( 'sqlite_sequence', __METHOD__ ) ) {
					$dbw->newDeleteQueryBuilder()
						->deleteFrom( 'sqlite_sequence' )
						->where( [ 'name' => $dbw->tableName( $table, 'raw' ) ] )
						->caller( __METHOD__ )
						->execute();
				}
				break;
		}
	}

	/** Makes the numbers of the wiki say what it has, which is nothing. */
	private function resetCounters( IMaintainableDatabase $dbw ): void {
		if ( $dbw->tableExists( 'site_stats', __METHOD__ ) ) {
			$dbw->newUpdateQueryBuilder()
				->update( 'site_stats' )
				->set( [
					'ss_total_edits' => 0,
					'ss_good_articles' => 0,
					'ss_total_pages' => 0,
					'ss_images' => 0,
				] )
				->where( IDatabase::ALL_ROWS )
				->caller( __METHOD__ )
				->execute();
		}

		if ( $dbw->tableExists( 'change_tag_def', __METHOD__ ) ) {
			$dbw->newUpdateQueryBuilder()
				->update( 'change_tag_def' )
				->set( [ 'ctd_count' => 0 ] )
				->where( IDatabase::ALL_ROWS )
				->caller( __METHOD__ )
				->execute();
		}
	}
}
