<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\ChangeTags\ChangeTagsStore;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\IContentHandlerFactory;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\Revision\SlotRoleRegistry;
use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use Throwable;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\TimestampFormat;
use function max;
use function wfTimestamp;

/** Puts an edit of the wiki that is imported into this wiki, as a page and an edit of it. */
class RemoteRevisionWriter {

	public function __construct(
		private readonly ChangeTagsStore $changeTagsStore,
		private readonly IConnectionProvider $connectionProvider,
		private readonly IContentHandlerFactory $contentHandlerFactory,
		private readonly RemoteUserResolver $userResolver,
		private readonly RevisionStore $revisionStore,
		private readonly SlotRoleRegistry $slotRoleRegistry,
		private readonly WikiPageFactory $wikiPageFactory,
	) {
	}

	/**
	 * @param bool $preserveIds Whether the page and the edit get the IDs that they have on the imported
	 *  wiki. An ID that is already used here is not taken, and the page or the edit gets a new one.
	 * @return ?RemoteWritten What was made, or null if the edit cannot be made on this wiki.
	 */
	public function write(
		Title $title,
		RemoteRevision $revision,
		bool $preserveIds,
		ExternalUserNames $userNames
	): ?RemoteWritten {
		$revisionRecord = $this->newRevisionRecord( $title, $revision, $userNames );
		if ( $revisionRecord === null ) {
			return null;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();

		$page = $this->wikiPageFactory->newFromTitle( $title );
		$page->loadPageData( IDBAccessObject::READ_LATEST );

		$created = !$page->exists();
		if ( $created ) {
			$pageId = $preserveIds ? $page->insertOn( $dbw, $revision->pageId ) : false;
			if ( !$pageId ) {
				$pageId = $page->insertOn( $dbw );
			}
		} else {
			$pageId = $page->getId();
			$existing = $this->findSame( $pageId, $revision );
			if ( $existing !== null ) {
				return new RemoteWritten( $pageId, $existing, false );
			}
		}

		if ( !$pageId ) {
			return null;
		}

		$previous = $this->revisionStore->newSelectQueryBuilder( $dbw )
			->joinComment()
			->where( [ 'rev_page' => $pageId ] )
			->andWhere( $dbw->expr( 'rev_timestamp', '<=', $dbw->timestamp( $revisionRecord->getTimestamp() ) ) )
			->orderBy( [ 'rev_timestamp', 'rev_id' ], SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchRow();

		$revisionRecord->setParentId( $previous ? (int)$previous->rev_id : 0 );
		$revisionRecord->setPageId( $pageId );

		if ( $preserveIds && !$this->revisionIdIsUsed( $revision->id ) ) {
			$revisionRecord->setId( $revision->id );
		}

		$latestId = $page->getLatest();
		$latest = $latestId ? $this->revisionStore->getRevisionById( $latestId, IDBAccessObject::READ_LATEST ) : null;

		$inserted = $this->revisionStore->insertRevisionOn( $revisionRecord, $dbw );
		if ( !$latest || $revisionRecord->getTimestamp() >= $latest->getTimestamp() ) {
			$page->updateRevisionOn( $dbw, $inserted, $latestId ?: null );
		}

		if ( $revision->tags ) {
			$this->changeTagsStore->addTags( $revision->tags, null, $inserted->getId() );
		}

		return new RemoteWritten( $pageId, $inserted->getId(), true );
	}

	/**
	 * Puts an edit of a page that was deleted on the imported wiki into the archive, where it can be
	 * restored from. The page does not need to exist, and is not made.
	 *
	 * @param bool $preserveIds Whether the edit, and the page it belonged to, keep the IDs that they had on the
	 *  imported wiki. An ID of an edit that is already used here is not taken.
	 * @return ?RemoteWritten What was made, or null if the edit cannot be made on this wiki. The page ID is 0.
	 */
	public function writeDeleted(
		Title $title,
		RemoteRevision $revision,
		bool $preserveIds,
		ExternalUserNames $userNames
	): ?RemoteWritten {
		$revisionRecord = $this->newRevisionRecord( $title, $revision, $userNames );
		if ( $revisionRecord === null ) {
			return null;
		}

		$existing = $this->findSameArchived( $title, $revision );
		if ( $existing !== null ) {
			return new RemoteWritten( 0, $existing, false );
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();

		$previous = $dbw->newSelectQueryBuilder()
			->select( 'ar_rev_id' )
			->from( 'archive' )
			->where( [
				'ar_namespace' => $title->getNamespace(),
				'ar_title' => $title->getDBkey(),
			] )
			->andWhere( $dbw->expr( 'ar_timestamp', '<=', $dbw->timestamp( $revisionRecord->getTimestamp() ) ) )
			->orderBy( [ 'ar_timestamp', 'ar_rev_id' ], SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchField();

		$revisionRecord->setParentId( $previous ? (int)$previous : 0 );

		// The edit is put in the revision table first, as that is where its text and slots are made, and is
		// moved from there to the archive in the way that deleting a page does.
		$revisionRecord->setPageId( max( $revision->pageId, 1 ) );

		if ( $preserveIds && !$this->revisionIdIsUsed( $revision->id ) ) {
			$revisionRecord->setId( $revision->id );
		}

		$inserted = $this->revisionStore->insertRevisionOn( $revisionRecord, $dbw );
		$this->archive(
			$title,
			$inserted->getId(),
			$preserveIds && $revision->pageId > 0 ? $revision->pageId : null
		);

		if ( $revision->tags ) {
			$this->changeTagsStore->addTags( $revision->tags, null, $inserted->getId() );
		}

		return new RemoteWritten( 0, $inserted->getId(), true );
	}

	private function archive( Title $title, int $revisionId, ?int $pageId ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$row = $dbw->newSelectQueryBuilder()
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
			->where( [ 'rev_id' => $revisionId ] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( !$row ) {
			return;
		}

		$dbw->newInsertQueryBuilder()
			->insertInto( 'archive' )
			->row( [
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
			] )
			->caller( __METHOD__ )
			->execute();

		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'revision' )
			->where( [ 'rev_id' => $revisionId ] )
			->caller( __METHOD__ )
			->execute();

		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'ip_changes' )
			->where( [ 'ipc_rev_id' => $revisionId ] )
			->caller( __METHOD__ )
			->execute();
	}

	/** Gives the ID of the archived edit that this wiki already has for the same time and text, if there is one. */
	private function findSameArchived( Title $title, RemoteRevision $revision ): ?int {
		if ( $revision->sha1 === '' ) {
			return null;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$rows = $this->revisionStore->newArchiveSelectQueryBuilder( $dbw )
			->joinComment()
			->where( [
				'ar_namespace' => $title->getNamespace(),
				'ar_title' => $title->getDBkey(),
				'ar_timestamp' => $dbw->timestamp( wfTimestamp( TimestampFormat::MW, $revision->timestamp ) ),
			] )
			->caller( __METHOD__ )
			->fetchResultSet();

		foreach ( $rows as $row ) {
			$existing = $this->revisionStore->newRevisionFromArchiveRow(
				$row,
				IDBAccessObject::READ_LATEST,
				$title
			);

			if ( RemoteHash::matches( $existing->getSha1(), $revision->sha1 ) ) {
				return (int)$row->ar_rev_id;
			}
		}

		return null;
	}

	/**
	 * Names what of an edit this wiki cannot keep, because the content model or the slot is not defined here.
	 * The edit can still be made without a slot, but not without the content model of its main slot.
	 *
	 * @return list<string> Each as "model:name" or "slot:name".
	 */
	public function findUnsupported( Title $title, RemoteRevision $revision ): array {
		$unsupported = [];
		foreach ( $revision->slots as $role => $slot ) {
			if ( !$this->slotRoleRegistry->isDefinedRole( $role ) ) {
				$unsupported[] = "slot:$role";
				continue;
			}

			$model = $slot['model'] !== '' ? $slot['model'] : $title->getContentModel();
			if ( !$this->contentHandlerFactory->isDefinedModel( $model ) ) {
				$unsupported[] = "model:$model";
			}
		}

		return $unsupported;
	}

	private function newRevisionRecord(
		Title $title,
		RemoteRevision $revision,
		ExternalUserNames $userNames
	): ?MutableRevisionRecord {
		$revisionRecord = new MutableRevisionRecord( $title );

		foreach ( $revision->slots as $role => $slot ) {
			if ( !$this->slotRoleRegistry->isDefinedRole( $role ) ) {
				continue;
			}

			$model = $slot['model'] !== '' ? $slot['model'] : $title->getContentModel();
			if ( !$this->contentHandlerFactory->isDefinedModel( $model ) ) {
				if ( $role === 'main' ) {
					return null;
				}

				continue;
			}

			$handler = $this->contentHandlerFactory->getContentHandler( $model );
			if ( $role === 'main' && !$handler->canBeUsedOn( $title ) ) {
				return null;
			}

			$format = $slot['format'] !== '' && $handler->isSupportedFormat( $slot['format'] ) ?
				$slot['format'] :
				null;

			try {
				$revisionRecord->setContent( $role, $handler->unserializeContent( $slot['content'], $format ) );
			} catch ( Throwable ) {
				if ( $role === 'main' ) {
					return null;
				}
			}
		}

		if ( !$revisionRecord->hasSlot( 'main' ) ) {
			return null;
		}

		$revisionRecord->setComment( CommentStoreComment::newUnsavedComment( $revision->comment ) );
		$revisionRecord->setMinorEdit( $revision->minor );
		$revisionRecord->setTimestamp( wfTimestamp( TimestampFormat::MW, $revision->timestamp ) );
		$revisionRecord->setUser( $this->userResolver->resolve( $revision->user, $userNames ) );

		return $revisionRecord;
	}

	/** Gives the ID of the edit that this wiki already has for the same time and text, if there is one. */
	private function findSame( int $pageId, RemoteRevision $revision ): ?int {
		if ( $revision->sha1 === '' ) {
			return null;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$ids = $dbw->newSelectQueryBuilder()
			->select( 'rev_id' )
			->from( 'revision' )
			->where( [
				'rev_page' => $pageId,
				'rev_timestamp' => $dbw->timestamp( wfTimestamp( TimestampFormat::MW, $revision->timestamp ) ),
			] )
			->caller( __METHOD__ )
			->fetchFieldValues();

		foreach ( $ids as $id ) {
			$existing = $this->revisionStore->getRevisionById( (int)$id, IDBAccessObject::READ_LATEST );
			if ( $existing && RemoteHash::matches( (string)$existing->getSha1(), $revision->sha1 ) ) {
				return (int)$id;
			}
		}

		return null;
	}

	/** An ID is used by the edits of pages that exist and by those that were deleted. */
	private function revisionIdIsUsed( int $id ): bool {
		$dbw = $this->connectionProvider->getPrimaryDatabase();

		return (bool)$dbw->newSelectQueryBuilder()
			->select( 'rev_id' )
			->from( 'revision' )
			->where( [ 'rev_id' => $id ] )
			->caller( __METHOD__ )
			->fetchField() ||
			(bool)$dbw->newSelectQueryBuilder()
				->select( 'ar_rev_id' )
				->from( 'archive' )
				->where( [ 'ar_rev_id' => $id ] )
				->caller( __METHOD__ )
				->fetchField();
	}
}
