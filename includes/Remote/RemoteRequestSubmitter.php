<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Status\Status;
use MediaWiki\User\User;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use Wikimedia\Rdbms\IConnectionProvider;
use function implode;
use function strlen;

/** Makes a request that imports a wiki from its address, after checking that it can be imported. */
class RemoteRequestSubmitter {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::EnableRemoteImports,
		ConfigNames::RemoteOptions,
	];

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly PreflightChecker $preflightChecker,
		private readonly RemoteCredentialStore $credentialStore,
		private readonly RemoteRequestStore $store,
		private readonly RemoteTargetPreparer $targetPreparer,
		private readonly ServiceOptions $options,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * @param User $user
	 * @param string $source The address of the wiki to import.
	 * @param string $target
	 * @param string $reason
	 * @param RemoteImportOptions $requested What the requester asked for, of which only what is
	 *  allowed is kept.
	 * @param ?RemoteCredentials $credentials The login to read the wiki with, or null to read it without.
	 *  It is kept encrypted until the request is over.
	 * @return Status The ID of the request as its value if it was made, or the problems if not.
	 */
	public function submit(
		User $user,
		string $source,
		string $target,
		string $reason,
		RemoteImportOptions $requested,
		?RemoteCredentials $credentials
	): Status {
		if ( !$this->options->get( ConfigNames::EnableRemoteImports ) ) {
			return Status::newFatal( 'requestimport-remote-disabled' );
		}

		if ( $credentials !== null ) {
			if ( !$this->credentialStore->isAvailable() ) {
				return Status::newFatal( 'requestimport-remote-credentials-unavailable' );
			}

			if (
				strlen( $credentials->username ) > RemoteCredentialStore::MAX_LENGTH ||
				strlen( $credentials->password ) > RemoteCredentialStore::MAX_LENGTH
			) {
				return Status::newFatal( 'requestimport-remote-credentials-too-long' );
			}
		}

		if ( $requested->clearWiki && !$user->isAllowed( 'requestimport-clearwiki' ) ) {
			return Status::newFatal( 'requestimport-remote-clear-denied' );
		}

		// A wiki that is emptied first has nothing that the IDs could clash with.
		if ( $requested->preserveIds && !$requested->clearWiki ) {
			$conflicts = $this->targetPreparer->findConflicts( $target );
			if ( $conflicts ) {
				return Status::newFatal( 'requestimport-remote-ids-not-empty', implode( ', ', $conflicts ) );
			}
		}

		// Every check reads a wiki that is not ours, so it counts against the same limit as the API.
		if ( $user->pingLimiter( 'requestimport-preflight' ) ) {
			return Status::newFatal( 'actionthrottledtext' );
		}

		$result = $this->preflightChecker->check( $source, $target, $user->getName(), $credentials );
		$info = $result->info;
		if ( !$result->isOK() || $info === null ) {
			$status = Status::newGood();
			foreach ( $result->problems as $problem ) {
				$status->fatal( $problem->kind->getMessageKey(), ...$problem->params );
			}

			return $status;
		}

		if ( strlen( $info->apiUrl ) > RemoteRequestStore::MAX_LENGTH ) {
			return Status::newFatal( PreflightProblemKind::InvalidUrl->getMessageKey() );
		}

		$options = $requested->limitTo( $this->options->get( ConfigNames::RemoteOptions ) );

		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$dbw->startAtomic( __METHOD__ );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_requests' )
			->row( [
				'request_source' => $source,
				'request_target' => $target,
				'request_reason' => $reason,
				'request_status' => RequestStatus::Pending->value,
				'request_actor' => $user->getActorId(),
				'request_timestamp' => $dbw->timestamp(),
				'request_type' => RequestType::Remote->value,
			] )
			->caller( __METHOD__ )
			->execute();

		$requestId = $dbw->insertId();
		$this->store->insert( $dbw, $requestId, $info, $options, $result->rights );
		if ( $credentials !== null ) {
			$this->credentialStore->insert( $dbw, $requestId, $credentials );
		}

		$dbw->endAtomic( __METHOD__ );
		return Status::newGood( $requestId );
	}
}
