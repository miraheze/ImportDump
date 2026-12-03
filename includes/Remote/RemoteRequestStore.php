<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\Platform\ISQLPlatform;
use function array_filter;
use function array_map;
use function array_values;
use function is_array;
use function is_string;
use function json_decode;
use function json_encode;
use function mb_strcut;
use function strval;
use const JSON_THROW_ON_ERROR;

/** Keeps what is known about the wiki of a request that imports a wiki from its address. */
class RemoteRequestStore {

	/** The most bytes that a name or an address of the wiki can have in its column. */
	public const int MAX_LENGTH = 255;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
	) {
	}

	/** Adds the wiki to a request that was just made, in the same transaction as the request. */

	/**
	 * @param IDatabase $dbw
	 * @param int $requestId
	 * @param RemoteWikiInfo $info
	 * @param RemoteImportOptions $options
	 * @param array<string, list<string>> $rights The rights that pages of the wiki need, each with some of those pages.
	 */
	public function insert(
		IDatabase $dbw,
		int $requestId,
		RemoteWikiInfo $info,
		RemoteImportOptions $options,
		array $rights
	): void {
		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_request_remote' )
			->row( [
				'request_id' => $requestId,
				'remote_api_url' => $info->apiUrl,
				'remote_site_name' => mb_strcut( $info->siteName, 0, self::MAX_LENGTH ),
				'remote_license_url' => mb_strcut( $info->rightsUrl, 0, self::MAX_LENGTH ),
				'remote_license_text' => mb_strcut( $info->rightsText, 0, self::MAX_LENGTH ),
				'remote_pages' => $info->pages,
				'remote_revisions' => $info->revisions,
				'remote_files' => $info->files,
				'remote_options' => $options->toJson(),
				'remote_rights' => $rights === [] ? null : json_encode( $rights, JSON_THROW_ON_ERROR ),
			] )
			->caller( __METHOD__ )
			->execute();
	}

	public function get( int $requestId ): ?RemoteRequest {
		$row = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN )
			->newSelectQueryBuilder()
			->select( ISQLPlatform::ALL_ROWS )
			->from( 'import_request_remote' )
			->where( [ 'request_id' => $requestId ] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( !$row ) {
			return null;
		}

		return new RemoteRequest(
			(int)$row->request_id,
			$row->remote_api_url,
			$row->remote_site_name,
			$row->remote_license_url,
			$row->remote_license_text,
			(int)$row->remote_pages,
			(int)$row->remote_revisions,
			(int)$row->remote_files,
			RemoteImportOptions::fromJson( $row->remote_options ),
			$this->decodeRights( $row->remote_rights )
		);
	}

	/** @return array<string, list<string>> */
	private function decodeRights( mixed $json ): array {
		$data = is_string( $json ) ? json_decode( $json, true ) : null;
		if ( !is_array( $data ) ) {
			return [];
		}

		$rights = [];
		foreach ( $data as $right => $titles ) {
			$rights[(string)$right] = array_values( array_filter(
				array_map( strval( ... ), (array)$titles ),
				static fn ( string $title ): bool => $title !== ''
			) );
		}

		return $rights;
	}
}
