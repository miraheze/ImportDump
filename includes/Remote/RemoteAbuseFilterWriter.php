<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\FilterStore;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\User;
use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use function implode;
use function is_array;
use function trim;

/**
 * Adds a filter of the wiki that is imported to the Abuse Filter extension of this wiki. It is added disabled,
 * as a filter that works on another wiki can block edits here, and its rules are checked as they are
 * when a filter is saved, so a filter that this wiki cannot read is left out. What the filter does when it
 * matches is not given by the wiki, as it only names the actions, so it is written in the notes of the filter.
 */
class RemoteAbuseFilterWriter {

	public function __construct(
		private readonly ActorNormalization $actorNormalization,
		private readonly IConnectionProvider $connectionProvider,
		private readonly FilterStore $filterStore,
	) {
	}

	/**
	 * @param RemoteAbuseFilter $remote
	 * @param bool $preserveId Whether the filter gets the ID that it has on the imported wiki. A filter that
	 *  already has that ID here is not added, as it would replace what is there.
	 * @return ?int The ID of the filter here, or null if it could not be added.
	 */
	public function write( RemoteAbuseFilter $remote, bool $preserveId = false ): ?int {
		$actions = $remote->actions ?
			implode( ', ', $remote->actions ) :
			Message::newFromKey( 'requestimport-abusefilter-no-actions' )->inContentLanguage()->text();

		$note = Message::newFromKey( 'requestimport-abusefilter-note' )
			->plaintextParams( $actions )
			->inContentLanguage()
			->text();

		$filter = MutableFilter::newDefault();
		$filter->setName( $remote->name );
		$filter->setRules( $remote->rules );
		$filter->setComments( trim( $remote->comments . "\n\n" . $note ) );
		$filter->setEnabled( false );
		$filter->setDeleted( $remote->deleted );
		$filter->setHidden( $remote->private );

		$user = User::newSystemUser( RequestManager::EXTENSION_USER, [ 'steal' => true ] );
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$fname = __METHOD__;

		$filterId = null;
		$dbw->startAtomic( $fname, IDatabase::ATOMIC_CANCELABLE );
		if ( $preserveId ) {
			$taken = $dbw->newSelectQueryBuilder()
				->select( 'af_id' )
				->from( 'abuse_filter' )
				->where( [ 'af_id' => $remote->id ] )
				->caller( $fname )
				->fetchField();

			if ( $taken !== false ) {
				$dbw->endAtomic( $fname );
				return null;
			}

			// The store only takes an ID for a filter that is there, so an empty one is put in first. It is
			// filled in by saving the filter, which also checks its rules and writes its history.
			$dbw->newInsertQueryBuilder()
				->insertInto( 'abuse_filter' )
				->row( [
					'af_id' => $remote->id,
					'af_pattern' => '',
					'af_actor' => $this->actorNormalization->acquireActorId( $user, $dbw ),
					'af_timestamp' => $dbw->timestamp(),
					'af_enabled' => 0,
				] )
				->caller( $fname )
				->execute();

			$filterId = $remote->id;
		}

		$status = $this->filterStore->saveFilter(
			new UltimateAuthority( $user ),
			$filterId,
			$filter,
			MutableFilter::newDefault()
		);

		$value = $status->getValue();
		if ( !$status->isOK() || !is_array( $value ) ) {
			$dbw->cancelAtomic( $fname );
			return null;
		}

		$dbw->endAtomic( $fname );
		return (int)$value[0];
	}
}
