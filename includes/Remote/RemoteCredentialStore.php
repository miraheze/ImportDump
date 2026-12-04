<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;

/** Keeps the login of a request that imports a wiki that cannot be read without one. */
class RemoteCredentialStore {

	/** The most characters that a username or a password can have. */
	public const int MAX_LENGTH = 255;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly CredentialCipher $cipher,
	) {
	}

	/** Whether logins can be stored, which needs the secret to be set. */
	public function isAvailable(): bool {
		return $this->cipher->isConfigured();
	}

	/** Adds the login to a request that was just made, in the same transaction as the request. */
	public function insert( IDatabase $dbw, int $requestId, RemoteCredentials $credentials ): void {
		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_request_credentials' )
			->row( [
				'request_id' => $requestId,
				'credential_username' => $credentials->username,
				'credential_secret' => $this->cipher->encrypt(
					$requestId,
					$credentials->username,
					$credentials->password
				),
				'credential_timestamp' => $dbw->timestamp(),
			] )
			->caller( __METHOD__ )
			->execute();
	}

	/** The name of the login, which is safe to show. It is null if the request has none. */
	public function getUsername( int $requestId ): ?string {
		$username = $this->getPrimary()
			->newSelectQueryBuilder()
			->select( 'credential_username' )
			->from( 'import_request_credentials' )
			->where( [ 'request_id' => $requestId ] )
			->caller( __METHOD__ )
			->fetchField();

		return $username === false ? null : $username;
	}

	/** The login with its password, for the job that reads the wiki. It is null if it cannot be read. */
	public function get( int $requestId ): ?RemoteCredentials {
		$row = $this->getPrimary()
			->newSelectQueryBuilder()
			->select( [ 'credential_username', 'credential_secret' ] )
			->from( 'import_request_credentials' )
			->where( [ 'request_id' => $requestId ] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( !$row || !$this->isAvailable() ) {
			return null;
		}

		$password = $this->cipher->decrypt( $requestId, $row->credential_username, $row->credential_secret );
		return $password === null ? null : new RemoteCredentials( $row->credential_username, $password );
	}

	public function delete( int $requestId ): void {
		$this->getPrimary()
			->newDeleteQueryBuilder()
			->deleteFrom( 'import_request_credentials' )
			->where( [ 'request_id' => $requestId ] )
			->caller( __METHOD__ )
			->execute();
	}

	private function getPrimary(): IDatabase {
		return $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
	}
}
