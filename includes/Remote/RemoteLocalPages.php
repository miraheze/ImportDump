<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Page\LinkCache;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\SelectQueryBuilder;
use function array_chunk;
use function array_map;

/** Looks at the pages of this wiki by their ID or title, and moves them and their edits as an import needs. */
class RemoteLocalPages {

	/** How many edits are looked at or changed in one query. */
	private const int BATCH_SIZE = 500;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly LinkCache $linkCache,
	) {
	}

	/** The ID of the page that has a title, or null if there is none. */
	public function findId( Title $title ): ?int {
		$id = $this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( 'page_id' )
			->from( 'page' )
			->where( [ 'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )
			->fetchField();

		return $id === false ? null : (int)$id;
	}

	/** The title that a page has, or null if there is no such page. */
	public function getTitle( int $pageId ): ?Title {
		$row = $this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( [ 'page_namespace', 'page_title' ] )
			->from( 'page' )
			->where( [ 'page_id' => $pageId ] )
			->caller( __METHOD__ )
			->fetchRow();

		return $row ? Title::makeTitle( (int)$row->page_namespace, $row->page_title ) : null;
	}

	/** Gives a page another title. What is at that title is left for the caller to deal with. */
	public function setTitle( int $pageId, Title $title ): void {
		$before = $this->getTitle( $pageId );
		if ( $before !== null ) {
			$this->linkCache->clearLink( $before );
		}

		$this->connectionProvider->getPrimaryDatabase()->newUpdateQueryBuilder()
			->update( 'page' )
			->set( [ 'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey() ] )
			->where( [ 'page_id' => $pageId ] )
			->caller( __METHOD__ )
			->execute();

		$this->linkCache->clearLink( $title );
	}

	/**
	 * Deletes a page and puts its edits in the archive, which is what deleting a page does.
	 *
	 * @param int $pageId
	 * @param Title $title The title that the page has.
	 * @return list<int> The IDs of the edits that were put in the archive.
	 */
	public function archive( int $pageId, Title $title ): array {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$rows = $dbw->newSelectQueryBuilder()
			->select( [
				'rev_actor',
				'rev_comment_id',
				'rev_deleted',
				'rev_id',
				'rev_len',
				'rev_minor_edit',
				'rev_parent_id',
				'rev_timestamp',
			] )
			->from( 'revision' )
			->where( [ 'rev_page' => $pageId ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$archived = [];
		foreach ( $rows as $row ) {
			$archived[] = [
				'ar_namespace' => $title->getNamespace(),
				'ar_title' => $title->getDBkey(),
				'ar_actor' => $row->rev_actor,
				'ar_comment_id' => $row->rev_comment_id,
				'ar_timestamp' => $row->rev_timestamp,
				'ar_minor_edit' => $row->rev_minor_edit,
				'ar_rev_id' => $row->rev_id,
				'ar_parent_id' => $row->rev_parent_id,
				'ar_len' => $row->rev_len,
				'ar_page_id' => $pageId,
				'ar_deleted' => $row->rev_deleted,
			];
		}

		foreach ( array_chunk( $archived, self::BATCH_SIZE ) as $batch ) {
			$dbw->newInsertQueryBuilder()
				->insertInto( 'archive' )
				->ignore()
				->rows( $batch )
				->caller( __METHOD__ )
				->execute();
		}

		$ids = array_map( static fn ( array $row ): int => (int)$row['ar_rev_id'], $archived );
		foreach ( array_chunk( $ids, self::BATCH_SIZE ) as $batch ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'ip_changes' )
				->where( [ 'ipc_rev_id' => $batch ] )
				->caller( __METHOD__ )
				->execute();
		}

		foreach ( [
			'revision' => 'rev_page',
			'page_restrictions' => 'pr_page',
			'redirect' => 'rd_from',
			'page_props' => 'pp_page',
			'page' => 'page_id',
		] as $table => $field ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( $table )
				->where( [ $field => $pageId ] )
				->caller( __METHOD__ )
				->execute();
		}

		$this->linkCache->clearLink( $title );

		return $ids;
	}

	/**
	 * Takes edits out of the archive, so that they can be written as the edits of a page again. The text of an
	 * edit stays where it is, as it is written again with the edit.
	 *
	 * @param list<int> $revisionIds
	 */
	public function unarchive( array $revisionIds ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		foreach ( array_chunk( $revisionIds, self::BATCH_SIZE ) as $batch ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'slots' )
				->where( [ 'slot_revision_id' => $batch ] )
				->caller( __METHOD__ )
				->execute();

			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'archive' )
				->where( [ 'ar_rev_id' => $batch ] )
				->caller( __METHOD__ )
				->execute();
		}
	}

	/**
	 * @param list<int> $revisionIds
	 * @return array<int, int> The ID of the page that each edit is on, by the ID of the edit. Edits that are not
	 *  here are left out.
	 */
	public function getRevisionPages( array $revisionIds ): array {
		$dbr = $this->connectionProvider->getPrimaryDatabase();

		$pages = [];
		foreach ( array_chunk( $revisionIds, self::BATCH_SIZE ) as $batch ) {
			$result = $dbr->newSelectQueryBuilder()
				->select( [ 'rev_id', 'rev_page' ] )
				->from( 'revision' )
				->where( [ 'rev_id' => $batch ] )
				->caller( __METHOD__ )
				->fetchResultSet();

			foreach ( $result as $row ) {
				$pages[(int)$row->rev_id] = (int)$row->rev_page;
			}
		}

		return $pages;
	}

	/**
	 * Makes edits the edits of another page.
	 *
	 * @param list<int> $revisionIds
	 * @param int $pageId
	 */
	public function moveRevisions( array $revisionIds, int $pageId ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		foreach ( array_chunk( $revisionIds, self::BATCH_SIZE ) as $batch ) {
			$dbw->newUpdateQueryBuilder()
				->update( 'revision' )
				->set( [ 'rev_page' => $pageId ] )
				->where( [ 'rev_id' => $batch ] )
				->caller( __METHOD__ )
				->execute();
		}
	}

	/** Points a page at its newest edit, if it has any. */
	public function refreshLatest( int $pageId ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$row = $dbw->newSelectQueryBuilder()
			->select( [ 'rev_id', 'rev_len' ] )
			->from( 'revision' )
			->where( [ 'rev_page' => $pageId ] )
			->orderBy( [ 'rev_timestamp', 'rev_id' ], SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchRow();

		if ( !$row ) {
			return;
		}

		$dbw->newUpdateQueryBuilder()
			->update( 'page' )
			->set( [ 'page_latest' => (int)$row->rev_id, 'page_len' => (int)$row->rev_len ] )
			->where( [ 'page_id' => $pageId ] )
			->caller( __METHOD__ )
			->execute();

		$title = $this->getTitle( $pageId );
		if ( $title !== null ) {
			$this->linkCache->clearLink( $title );
		}
	}
}
