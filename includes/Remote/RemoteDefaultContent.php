<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Page\DeletePageFactory;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\User\User;
use Miraheze\RequestImport\Request\RequestManager;
use RuntimeException;
use Wikimedia\Rdbms\IConnectionProvider;
use function array_map;
use function array_values;
use function intval;

/**
 * Removes the pages that a new wiki comes with, such as its main page, as they take the first IDs that the
 * pages, edits and logs of an imported wiki have. Nothing of them is kept, not even as deleted pages, since the
 * archive would use the IDs of the edits as well.
 */
class RemoteDefaultContent {

	public function __construct(
		private readonly DeletePageFactory $deletePageFactory,
		private readonly IConnectionProvider $connectionProvider,
		private readonly WikiPageFactory $wikiPageFactory,
	) {
	}

	/** @return int How many pages were removed. */
	public function clear(): int {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$rows = $dbw->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'page' )
			->caller( __METHOD__ )
			->fetchResultSet();

		$performer = User::newSystemUser( RequestManager::EXTENSION_USER, [ 'steal' => true ] );
		$removed = 0;
		foreach ( $rows as $row ) {
			$page = $this->wikiPageFactory->newFromID( (int)$row->page_id );
			if ( $page === null ) {
				continue;
			}

			$revisionIds = array_map( intval( ... ), $dbw->newSelectQueryBuilder()
				->select( 'rev_id' )
				->from( 'revision' )
				->where( [ 'rev_page' => (int)$row->page_id ] )
				->caller( __METHOD__ )
				->fetchFieldValues() );

			$status = $this->deletePageFactory->newDeletePage( $page, $performer )
				->forceImmediate( true )
				->deleteUnsafe( 'Making room for an import' );
			if ( !$status->isOK() ) {
				throw new RuntimeException( "The default page {$row->page_title} could not be removed" );
			}

			$this->purge( $revisionIds, (int)$row->page_namespace, (string)$row->page_title );
			$removed++;
		}

		return $removed;
	}

	/**
	 * Removes what deleting a page leaves behind: its edits in the archive, their content, their tags and recent
	 * changes, and the line in the deletion log, which would use the first log ID.
	 *
	 * @param list<int> $revisionIds
	 */
	private function purge( array $revisionIds, int $namespace, string $title ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase();

		if ( $revisionIds ) {
			$contentIds = array_values( array_map( intval( ... ), $dbw->newSelectQueryBuilder()
				->select( 'slot_content_id' )
				->from( 'slots' )
				->where( [ 'slot_revision_id' => $revisionIds ] )
				->caller( __METHOD__ )
				->fetchFieldValues() ) );

			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'slots' )
				->where( [ 'slot_revision_id' => $revisionIds ] )
				->caller( __METHOD__ )
				->execute();

			if ( $contentIds ) {
				$dbw->newDeleteQueryBuilder()
					->deleteFrom( 'content' )
					->where( [ 'content_id' => $contentIds ] )
					->caller( __METHOD__ )
					->execute();
			}

			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'archive' )
				->where( [ 'ar_rev_id' => $revisionIds ] )
				->caller( __METHOD__ )
				->execute();

			// What deleting a page leaves that points at the edits: the tags they had and their lines in the
			// recent changes.
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'change_tag' )
				->where( [ 'ct_rev_id' => $revisionIds ] )
				->caller( __METHOD__ )
				->execute();

			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'recentchanges' )
				->where( [ 'rc_this_oldid' => $revisionIds ] )
				->caller( __METHOD__ )
				->execute();
		}

		$logIds = array_map( intval( ... ), $dbw->newSelectQueryBuilder()
			->select( 'log_id' )
			->from( 'logging' )
			->where( [
				'log_type' => 'delete',
				'log_namespace' => $namespace,
				'log_title' => $title,
			] )
			->caller( __METHOD__ )
			->fetchFieldValues() );

		if ( !$logIds ) {
			return;
		}

		$fields = [
			'recentchanges' => 'rc_logid',
			'log_search' => 'ls_log_id',
			'change_tag' => 'ct_log_id',
			'logging' => 'log_id',
		];

		foreach ( $fields as $table => $field ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( $table )
				->where( [ $field => $logIds ] )
				->caller( __METHOD__ )
				->execute();
		}
	}
}
