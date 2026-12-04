<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\CommentStore\CommentStore;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\RestrictionStore;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Timestamp\TimestampFormat;
use function in_array;
use function wfTimestamp;
use function wfTimestampNow;

/**
 * Puts the restrictions of a page of the wiki that is imported on the page here. A restriction that this wiki
 * does not have the level or the kind of, or that has run out, is left out. A restriction that the page has
 * here already is kept, so that what the wiki has set up is not changed by an import.
 */
class RemoteProtectionWriter {

	public const array CONSTRUCTOR_OPTIONS = [
		MainConfigNames::CascadingRestrictionLevels,
		MainConfigNames::RestrictionLevels,
	];

	public function __construct(
		private readonly CommentStore $commentStore,
		private readonly IConnectionProvider $connectionProvider,
		private readonly RestrictionStore $restrictionStore,
		private readonly ServiceOptions $options,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/** @return int How many restrictions were put on the page or the title. */
	public function write( Title $title, RemoteProtection $protection ): int {
		$added = $protection->exists ?
			$this->writePage( $title, $protection ) :
			$this->writeTitle( $title, $protection );

		if ( $added > 0 ) {
			$this->restrictionStore->flushRestrictions( $title );
		}

		return $added;
	}

	/**
	 * Makes what restricts a page or a title the same as on the imported wiki, which takes away what is not there
	 * any more.
	 *
	 * @return int How many restrictions were put on the page or the title.
	 */
	public function replace( Title $title, ?RemoteProtection $protection ): int {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$pageId = $title->getArticleID( IDBAccessObject::READ_LATEST );
		if ( $pageId > 0 ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'page_restrictions' )
				->where( [ 'pr_page' => $pageId ] )
				->caller( __METHOD__ )
				->execute();
		}

		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'protected_titles' )
			->where( [ 'pt_namespace' => $title->getNamespace(), 'pt_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )
			->execute();

		$added = $protection === null ? 0 : $this->write( $title, $protection );
		$this->restrictionStore->flushRestrictions( $title );

		return $added;
	}

	private function writePage( Title $title, RemoteProtection $protection ): int {
		$pageId = $title->getArticleID( IDBAccessObject::READ_LATEST );
		if ( $pageId === 0 ) {
			return 0;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$applicable = $this->restrictionStore->listApplicableRestrictionTypes( $title );
		$cascading = $this->options->get( MainConfigNames::CascadingRestrictionLevels );

		$added = 0;
		foreach ( $protection->restrictions as $type => $restriction ) {
			$expiry = $this->getExpiry( $restriction['expiry'] );
			if (
				$expiry === null ||
				!in_array( $type, $applicable, true ) ||
				!$this->isLevelKnown( $restriction['level'] ) ||
				$this->hasRestriction( $pageId, $type )
			) {
				continue;
			}

			$cascade = $type === 'edit' && $protection->cascade && in_array( $restriction['level'], $cascading, true );
			$dbw->newInsertQueryBuilder()
				->insertInto( 'page_restrictions' )
				->row( [
					'pr_page' => $pageId,
					'pr_type' => $type,
					'pr_level' => $restriction['level'],
					'pr_cascade' => $cascade ? 1 : 0,
					'pr_expiry' => $dbw->encodeExpiry( $expiry ),
				] )
				->caller( __METHOD__ )
				->execute();

			$added++;
		}

		return $added;
	}

	private function writeTitle( Title $title, RemoteProtection $protection ): int {
		$restriction = $protection->restrictions['create'] ?? null;
		$expiry = $restriction === null ? null : $this->getExpiry( $restriction['expiry'] );
		if (
			$restriction === null ||
			$expiry === null ||
			$title->exists() ||
			!$this->isLevelKnown( $restriction['level'] )
		) {
			return 0;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$exists = $dbw->newSelectQueryBuilder()
			->select( 'pt_title' )
			->from( 'protected_titles' )
			->where( [ 'pt_namespace' => $title->getNamespace(), 'pt_title' => $title->getDBkey() ] )
			->caller( __METHOD__ )
			->fetchField();

		if ( $exists !== false ) {
			return 0;
		}

		$timestamp = $protection->timestamp === '' ? wfTimestampNow() : wfTimestamp(
			TimestampFormat::MW,
			$protection->timestamp
		);

		$dbw->newInsertQueryBuilder()
			->insertInto( 'protected_titles' )
			->row( [
				'pt_namespace' => $title->getNamespace(),
				'pt_title' => $title->getDBkey(),
				'pt_create_perm' => $restriction['level'],
				'pt_timestamp' => $dbw->timestamp( $timestamp ),
				'pt_expiry' => $dbw->encodeExpiry( $expiry ),
				'pt_user' => 0,
			] + $this->commentStore->insert( $dbw, 'pt_reason', $protection->reason ) )
			->caller( __METHOD__ )
			->execute();

		return 1;
	}

	private function isLevelKnown( string $level ): bool {
		return $level !== '' && in_array( $level, $this->options->get( MainConfigNames::RestrictionLevels ), true );
	}

	private function hasRestriction( int $pageId, string $type ): bool {
		return (bool)$this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( 'pr_id' )
			->from( 'page_restrictions' )
			->where( [ 'pr_page' => $pageId, 'pr_type' => $type ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	/** @return ?string "infinity" or a time that is not over yet, or null if the restriction has run out. */
	private function getExpiry( string $expiry ): ?string {
		if ( $expiry === 'infinity' || $expiry === '' ) {
			return 'infinity';
		}

		$timestamp = wfTimestamp( TimestampFormat::MW, $expiry );
		return $timestamp === false || $timestamp <= wfTimestampNow() ? null : $timestamp;
	}
}
