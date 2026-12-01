<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use InvalidArgumentException;
use MediaWiki\ChangeTags\ChangeTagsStore;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\IContentHandlerFactory;
use MediaWiki\Context\RequestContext;
use MediaWiki\Page\WikiPageFactory;
use MediaWiki\Revision\MutableRevisionRecord;
use MediaWiki\Revision\RevisionStore;
use MediaWiki\Revision\SlotRoleRegistry;
use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use Throwable;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\SelectQueryBuilder;
use Wikimedia\Timestamp\TimestampFormat;
use function Wikimedia\base_convert;
use function wfTimestamp;

/** Puts an edit of the wiki that is imported into this wiki, as a page and an edit of it. */
class RemoteRevisionWriter {

	/** The name that is used for an edit whose user the wiki hides. */
	private const string HIDDEN_USER = 'Unknown user';

	public function __construct(
		private readonly ChangeTagsStore $changeTagsStore,
		private readonly IConnectionProvider $connectionProvider,
		private readonly IContentHandlerFactory $contentHandlerFactory,
		private readonly RevisionStore $revisionStore,
		private readonly SlotRoleRegistry $slotRoleRegistry,
		private readonly UserFactory $userFactory,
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
		$revisionRecord->setUser( $this->getUser( $revision->user, $userNames ) );

		return $revisionRecord;
	}

	private function getUser( string $name, ExternalUserNames $userNames ): User {
		$name = $userNames->applyPrefix( $name !== '' ? $name : self::HIDDEN_USER );

		$user = $this->userFactory->newFromName( $name );
		$userId = $user ? $user->getId() : 0;
		$userText = $user ? $user->getName() : $name;

		try {
			return $this->userFactory->newFromAnyId( $userId, $userText );
		} catch ( InvalidArgumentException ) {
			return RequestContext::getMain()->getUser();
		}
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

		foreach ( $this->revisionStore->getRevisionsByIds( $ids ) as $id => $existing ) {
			if ( $existing && $this->hasSameHash( $existing->getSha1(), $revision->sha1 ) ) {
				return (int)$id;
			}
		}

		return null;
	}

	/** The hash is hexadecimal on the imported wiki, and base 36 here. */
	private function hasSameHash( string $local, string $remote ): bool {
		return $local === $remote || $local === base_convert( $remote, 16, 36, 31 );
	}

	private function revisionIdIsUsed( int $id ): bool {
		return (bool)$this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( 'rev_id' )
			->from( 'revision' )
			->where( [ 'rev_id' => $id ] )
			->caller( __METHOD__ )
			->fetchField();
	}
}
