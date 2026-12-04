<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Interwiki\InterwikiLookup;
use Wikimedia\Rdbms\IConnectionProvider;
use function preg_match;
use function str_contains;
use function strlen;
use function strtolower;

/**
 * Adds the interwiki prefixes of the wiki that is imported that this wiki does not have. A prefix that is
 * here already is left as it is, as links all over the wiki use it. A prefix is never made local, which
 * would make its links look like links to this wiki.
 */
class RemoteInterwikiWriter {

	private const int MAX_PREFIX_LENGTH = 32;
	private const int MAX_URL_LENGTH = 1000;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly InterwikiLookup $interwikiLookup,
	) {
	}

	/** Whether a prefix can be added, which it cannot if its name or its address is not what the wiki allows. */
	public function isValid( RemoteInterwiki $interwiki ): bool {
		$prefix = strtolower( $interwiki->prefix );
		return strlen( $prefix ) <= self::MAX_PREFIX_LENGTH &&
			preg_match( '/^[a-z0-9][a-z0-9_.-]*$/', $prefix ) === 1 &&
			strlen( $interwiki->url ) <= self::MAX_URL_LENGTH &&
			preg_match( '#^(https?:)?//#i', $interwiki->url ) === 1 &&
			str_contains( $interwiki->url, '$1' );
	}

	/** @return bool Whether the prefix was added, which it is not if it is not valid or is here already. */
	public function write( RemoteInterwiki $interwiki ): bool {
		if ( !$this->isValid( $interwiki ) ) {
			return false;
		}

		$prefix = strtolower( $interwiki->prefix );
		$api = preg_match( '#^https?://#i', $interwiki->api ) ? $interwiki->api : '';

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$dbw->newInsertQueryBuilder()
			->insertInto( 'interwiki' )
			->ignore()
			->row( [
				'iw_prefix' => $prefix,
				'iw_url' => $interwiki->url,
				'iw_api' => $api,
				'iw_wikiid' => '',
				'iw_local' => 0,
				'iw_trans' => 0,
			] )
			->caller( __METHOD__ )
			->execute();

		if ( $dbw->affectedRows() === 0 ) {
			return false;
		}

		$this->interwikiLookup->invalidateCache( $prefix );
		return true;
	}
}
