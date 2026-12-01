<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Extension\AbuseFilter\Filter\MutableFilter;
use MediaWiki\Extension\AbuseFilter\FilterStore;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\User\User;
use Miraheze\RequestImport\Request\RequestManager;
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
		private readonly FilterStore $filterStore,
	) {
	}

	/** @return ?int The ID of the filter here, or null if it could not be added. */
	public function write( RemoteAbuseFilter $remote ): ?int {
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
		$status = $this->filterStore->saveFilter(
			new UltimateAuthority( $user ),
			null,
			$filter,
			MutableFilter::newDefault()
		);

		$value = $status->getValue();
		return $status->isOK() && is_array( $value ) ? (int)$value[0] : null;
	}
}
