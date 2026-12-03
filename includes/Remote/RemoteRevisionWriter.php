<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\ChangeTags\ChangeTagsStore;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Content\IContentHandlerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Permissions\Authority;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\Revision\SlotRoleRegistry;
use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use Throwable;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\TimestampFormat;
use function array_filter;
use function array_keys;
use function array_map;
use function array_values;
use function implode;
use function max;
use function strlen;
use function strval;
use function wfTimestamp;
use const CONTENT_MODEL_TEXT;

/**
 * Puts an edit of the wiki that is imported into this wiki, as a page and an edit of it.
 *
 * The edits of a batch are written between startBatch() and finishBatch(). What is the same for every edit of a
 * page, such as the page itself and which edit was the latest, is only looked up once for the batch, and the page
 * is pointed at its newest edit once. Without a batch, each edit does all of that for itself.
 */
class RemoteRevisionWriter {

	/** @var bool Whether the edits are written in a batch, which saves the pages when it finishes. */
	private bool $batching = false;

	/** @var ?array<int, true> The IDs of edits that are used here, when they were looked up for the batch. */
	private ?array $usedIds = null;

	/** @var array<string, RemotePageState> What is known about the pages that the batch wrote to, by title. */
	private array $pages = [];

	/** @var ?Authority Who the edits are written for, or null if nothing is held back for their rights. */
	private ?Authority $requester = null;

	/** @var array<string, array<string, true>> The titles that were left out for their rights, by the rights. */
	private array $withheld = [];

	public const array CONSTRUCTOR_OPTIONS = [
		MainConfigNames::MaxArticleSize,
	];

	public function __construct(
		private readonly ChangeTagsStore $changeTagsStore,
		private readonly IConnectionProvider $connectionProvider,
		private readonly IContentHandlerFactory $contentHandlerFactory,
		private readonly RemotePageRights $pageRights,
		private readonly RemoteUserResolver $userResolver,
		private readonly RevisionStore $revisionStore,
		private readonly ServiceOptions $options,
		private readonly SlotRoleRegistry $slotRoleRegistry,
		private readonly WikiPageFactory $wikiPageFactory,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * Sets who the edits are written for. Pages that need rights that they lack are left out, and are kept to tell
	 * which when the import is done.
	 */
	public function setRequester( ?Authority $requester ): void {
		$this->requester = $requester;
		$this->withheld = [];
	}

	/** Whether the requester has the rights that are needed to edit the title, which are those of its kind of page. */
	public function mayWrite( Title $title ): bool {
		return !$this->getMissingRights( $title );
	}

	/** @return array<string, list<string>> The pages that were left out for their rights, by the rights that lacked. */
	public function getWithheld(): array {
		return array_map(
			static fn ( array $titles ): array => array_map( strval( ... ), array_keys( $titles ) ),
			$this->withheld
		);
	}

	/** @return list<string> The rights that are needed to edit the title that the requester does not have. */
	private function getMissingRights( Title $title ): array {
		$requester = $this->requester;
		if ( $requester === null ) {
			return [];
		}

		return array_values( array_filter(
			$this->pageRights->getRequiredRights( $title ),
			static fn ( string $right ): bool => !$requester->isAllowed( $right )
		) );
	}

	/**
	 * Starts writing the edits of a batch.
	 *
	 * @param bool $preserveIds Whether the edits keep their IDs, so that the IDs that are used here are looked up
	 *  once for all of them.
	 * @param list<int> $revisionIds The IDs that the edits have on the imported wiki.
	 */
	public function startBatch( bool $preserveIds, array $revisionIds ): void {
		$this->pages = [];
		$this->batching = true;
		$this->usedIds = $preserveIds ? $this->findUsedIds( $revisionIds ) : null;
	}

	/** Points the pages of the batch at their newest edit, and ends the batch. */
	public function finishBatch(): void {
		try {
			$this->savePages();
		} finally {
			$this->abortBatch();
		}
	}

	/** Ends the batch without pointing the pages at their newest edit. */
	public function abortBatch(): void {
		$this->pages = [];
		$this->batching = false;
		$this->usedIds = null;
	}

	/** @return array<int, true> */
	private function findUsedIds( array $revisionIds ): array {
		if ( !$revisionIds ) {
			return [];
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$used = [];
		$live = $dbw->newSelectQueryBuilder()
			->select( 'rev_id' )
			->from( 'revision' )
			->where( [ 'rev_id' => $revisionIds ] )
			->caller( __METHOD__ )
			->fetchFieldValues();

		$archived = $dbw->newSelectQueryBuilder()
			->select( 'ar_rev_id' )
			->from( 'archive' )
			->where( [ 'ar_rev_id' => $revisionIds ] )
			->caller( __METHOD__ )
			->fetchFieldValues();

		foreach ( [ ...$live, ...$archived ] as $id ) {
			$used[(int)$id] = true;
		}

		return $used;
	}

	private function savePages(): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		foreach ( $this->pages as $known ) {
			if ( $known->newest !== null ) {
				$known->page->updateRevisionOn( $dbw, $known->newest, $known->latestId ?: null );
			}
		}

		$this->pages = [];
	}

	/**
	 * Gives what is known about the page of a title, which is looked up the first time that the page is needed.
	 *
	 * @param Title $title
	 * @param RemoteRevision $revision
	 * @param bool $preserveIds Whether a page that is made takes the ID that it has on the imported wiki.
	 * @return ?string The key of the page in what is known, or null if the page could not be made.
	 */
	private function getPage( Title $title, RemoteRevision $revision, bool $preserveIds ): ?string {
		$key = $title->getPrefixedDBkey();
		if ( isset( $this->pages[$key] ) ) {
			return $key;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$page = $this->wikiPageFactory->newFromTitle( $title );
		$page->loadPageData( IDBAccessObject::READ_LATEST );

		$created = !$page->exists();
		$latestId = 0;
		$latestTime = null;
		if ( $created ) {
			if ( $preserveIds && $revision->pageId > 0 ) {
				$pageId = $page->insertOn( $dbw, $revision->pageId );
				if ( !$pageId ) {
					throw new RemoteIdCollision( 'page', $revision->pageId );
				}
			} else {
				$pageId = $page->insertOn( $dbw );
			}
		} else {
			$pageId = $page->getId();
			$latestId = $page->getLatest();
			$latest = $latestId ?
				$this->revisionStore->getRevisionById( $latestId, IDBAccessObject::READ_LATEST ) :
				null;
			$latestTime = $latest?->getTimestamp();
		}

		if ( !$pageId ) {
			return null;
		}

		$this->pages[$key] = new RemotePageState( $page, (int)$pageId, $created, $latestId, $latestTime );

		return $key;
	}

	/** Remembers an edit as the one that the page is pointed at, if it is newer than what the page has. */
	private function noteNewest( string $key, RevisionRecord $record ): void {
		$known = $this->pages[$key];
		$time = $record->getTimestamp();
		if ( $known->latestTime !== null && $time < $known->latestTime ) {
			return;
		}

		if ( $known->newest === null || $time >= $known->newest->getTimestamp() ) {
			$known->newest = $record;
		}
	}

	/**
	 * @param Title $title
	 * @param RemoteRevision $revision
	 * @param bool $preserveIds Whether the page and the edit get the IDs that they have on the imported
	 *  wiki. An ID that is already used here is not taken, and the page or the edit gets a new one.
	 * @param ExternalUserNames $userNames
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

		$key = $this->getPage( $title, $revision, $preserveIds );
		if ( $key === null ) {
			return null;
		}

		$pageId = $this->pages[$key]->id;

		// A page that was made just now has no edits yet, so there is nothing that the edit can be the same as.
		if ( !$this->pages[$key]->created ) {
			$existing = $this->findSame( $pageId, $revision );
			if ( $existing !== null ) {
				$this->noteNewest( $key, $existing );
				$this->saveIfNotBatching();
				return new RemoteWritten( $pageId, (int)$existing->getId(), false );
			}
		}

		$revisionRecord->setParentId( $this->findParentId( $key, $revisionRecord ) );
		$revisionRecord->setPageId( $pageId );

		if ( $preserveIds ) {
			if ( $this->revisionIdIsUsed( $revision->id ) ) {
				throw new RemoteIdCollision( 'revision', $revision->id );
			}

			$revisionRecord->setId( $revision->id );
		}

		$inserted = $this->revisionStore->insertRevisionOn( $revisionRecord, $dbw );
		if ( $this->usedIds !== null ) {
			$this->usedIds[(int)$inserted->getId()] = true;
		}

		$known = $this->pages[$key];
		$time = $inserted->getTimestamp();
		if ( $known->lastTime === null || $time >= $known->lastTime ) {
			$known->lastTime = $time;
			$known->lastId = (int)$inserted->getId();
		}

		$this->noteNewest( $key, $inserted );

		if ( $revision->tags ) {
			$this->changeTagsStore->addTags( $revision->tags, null, $inserted->getId() );
		}

		$this->saveIfNotBatching();

		return new RemoteWritten( $pageId, $inserted->getId(), true );
	}

	/**
	 * Writes an edit again with the text that the imported wiki has, in place of the edit that this wiki has, which
	 * keeps its ID, page and parent.
	 *
	 * @param Title $title
	 * @param RemoteRevision $revision
	 * @param int $localId The ID of the edit on this wiki.
	 * @param ExternalUserNames $userNames
	 * @return bool Whether the edit was written, which is not so if there is no such edit or it cannot be made here.
	 */
	public function replace(
		Title $title,
		RemoteRevision $revision,
		int $localId,
		ExternalUserNames $userNames
	): bool {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$row = $dbw->newSelectQueryBuilder()
			->select( [ 'rev_page', 'rev_parent_id' ] )
			->from( 'revision' )
			->where( [ 'rev_id' => $localId ] )
			->caller( __METHOD__ )
			->fetchRow();

		$revisionRecord = $row ? $this->newRevisionRecord( $title, $revision, $userNames ) : null;
		if ( !$row || $revisionRecord === null ) {
			return false;
		}

		$revisionRecord->setId( $localId );
		$revisionRecord->setPageId( (int)$row->rev_page );
		$revisionRecord->setParentId( (int)$row->rev_parent_id );

		$fields = [ 'slots' => 'slot_revision_id', 'ip_changes' => 'ipc_rev_id', 'revision' => 'rev_id' ];
		foreach ( $fields as $table => $field ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( $table )
				->where( [ $field => $localId ] )
				->caller( __METHOD__ )
				->execute();
		}

		$inserted = $this->revisionStore->insertRevisionOn( $revisionRecord, $dbw );

		$dbw->newUpdateQueryBuilder()
			->update( 'page' )
			->set( [ 'page_len' => $inserted->getSize() ] )
			->where( [ 'page_id' => (int)$row->rev_page, 'page_latest' => $localId ] )
			->caller( __METHOD__ )
			->execute();

		return true;
	}

	private function saveIfNotBatching(): void {
		if ( !$this->batching ) {
			$this->savePages();
		}
	}

	/**
	 * The edit that comes before one on its page, which is the newest edit with an earlier or the same time.
	 * The edits of a batch come oldest first, so for most of them it is the one that was written just before, and
	 * the page only has to be asked about the first. A page that was made just now has none before.
	 */
	private function findParentId( string $key, MutableRevisionRecord $revisionRecord ): int {
		$known = $this->pages[$key];
		$time = $revisionRecord->getTimestamp();

		if ( $known->lastTime === null && $known->created ) {
			return 0;
		}

		if (
			$known->lastTime !== null &&
			$known->lastId !== null &&
			$time > $known->lastTime &&
			( $known->latestTime === null || $time >= $known->latestTime )
		) {
			return $known->lastId;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$previous = $this->revisionStore->newSelectQueryBuilder( $dbw )
			->joinComment()
			->where( [ 'rev_page' => $known->id ] )
			->andWhere( $dbw->expr( 'rev_timestamp', '<=', $dbw->timestamp( $time ) ) )
			->orderBy( [ 'rev_timestamp', 'rev_id' ], SelectQueryBuilder::SORT_DESC )
			->caller( __METHOD__ )
			->fetchRow();

		return $previous ? (int)$previous->rev_id : 0;
	}

	/**
	 * Puts an edit of a page that was deleted on the imported wiki into the archive, where it can be
	 * restored from. The page does not need to exist, and is not made.
	 *
	 * @param Title $title
	 * @param RemoteRevision $revision
	 * @param bool $preserveIds Whether the edit, and the page it belonged to, keep the IDs that they had on the
	 *  imported wiki. An ID of an edit that is already used here is not taken.
	 * @param ExternalUserNames $userNames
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

		if ( $preserveIds ) {
			if ( $this->revisionIdIsUsed( $revision->id ) ) {
				throw new RemoteIdCollision( 'revision', $revision->id );
			}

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

	/** The most bytes that the text of a page can have here, which is what a save is limited to. */
	public function getMaxBytes(): int {
		return (int)$this->options->get( MainConfigNames::MaxArticleSize ) * 1024;
	}

	/** Whether the text of the edit is bigger than a page can be here, so that the edit cannot be written. */
	public function isTooLarge( RemoteRevision $revision ): bool {
		return strlen( $revision->slots['main']['content'] ?? '' ) > $this->getMaxBytes();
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
		$missing = $this->getMissingRights( $title );
		if ( $missing ) {
			$this->withheld[implode( ', ', $missing )][$title->getPrefixedText()] = true;
			return null;
		}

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
				$content = $handler->unserializeContent( $slot['content'], $format );
				// An edit that is bigger than what the wiki lets a page be is not written, as it is not by a save.
				if ( $content->getSize() > $this->getMaxBytes() ) {
					if ( $role === 'main' ) {
						return null;
					}

					continue;
				}

				if ( !$content->isValid() ) {
					// Kept as plain text, as an edit that is not valid for its model cannot be saved.
					$content = $this->contentHandlerFactory
						->getContentHandler( CONTENT_MODEL_TEXT )
						->unserializeContent( $slot['content'] );
				}

				$revisionRecord->setContent( $role, $content );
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
		$revisionRecord->setVisibility( $revision->deleted );
		$revisionRecord->setTimestamp( wfTimestamp( TimestampFormat::MW, $revision->timestamp ) );
		$revisionRecord->setUser( $this->userResolver->resolve( $revision->user, $userNames ) );

		return $revisionRecord;
	}

	/** Gives the edit that this wiki already has for the same time and text, if there is one. */
	private function findSame( int $pageId, RemoteRevision $revision ): ?RevisionRecord {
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
				return $existing;
			}
		}

		return null;
	}

	/** An ID is used by the edits of pages that exist and by those that were deleted. */
	private function revisionIdIsUsed( int $id ): bool {
		if ( $this->usedIds !== null ) {
			return isset( $this->usedIds[$id] );
		}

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
