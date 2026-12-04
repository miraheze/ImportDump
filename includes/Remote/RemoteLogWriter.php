<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function serialize;
use function wfTimestamp;
use const NS_MAIN;

/** Puts a line of a log of the wiki that is imported into the logs of this wiki, without announcing it. */
class RemoteLogWriter {

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteUserResolver $userResolver,
	) {
	}

	/**
	 * @param ?Title $title Null if the imported wiki hides which page the line is about.
	 * @param RemoteLogEntry $entry
	 * @param bool $preserveIds Whether the line gets the ID that it has on the imported wiki.
	 * @throws RemoteIdCollision If preserving the ID and this wiki uses that ID already.
	 * @param ExternalUserNames $userNames
	 * @return int The ID of the line on this wiki.
	 */
	public function write(
		?Title $title,
		RemoteLogEntry $entry,
		bool $preserveIds,
		ExternalUserNames $userNames
	): int {
		$dbw = $this->connectionProvider->getPrimaryDatabase();

		$logEntry = new ManualLogEntry( $entry->type, $entry->action );
		$logEntry->setPerformer( $this->userResolver->resolve( $entry->user, $userNames ) );
		$logEntry->setTarget( $title ?? Title::makeTitle( NS_MAIN, '-' ) );
		$logEntry->setTimestamp( wfTimestamp( TimestampFormat::MW, $entry->timestamp ) );
		$logEntry->setComment( $entry->comment );
		$logEntry->addTags( $entry->tags );

		$id = $logEntry->insert( $dbw );

		// What is kept of the line is as the wiki says, with the parameters as they are made for each type.
		$legacy = RemoteLogParams::getLegacy( $entry->params );
		$fields = [
			'log_params' => $legacy ?? ( $entry->params ? serialize( RemoteLogParams::convert(
				$entry->type, $entry->params
			) ) : '' ),
			'log_deleted' => $entry->deleted,
		];

		if ( $entry->page !== null ) {
			$fields['log_page'] = $entry->page;
		}

		if ( $title === null ) {
			$fields['log_namespace'] = NS_MAIN;
			$fields['log_title'] = '';
		}

		$dbw->newUpdateQueryBuilder()
			->update( 'logging' )
			->set( $fields )
			->where( [ 'log_id' => $id ] )
			->caller( __METHOD__ )
			->execute();

		if ( $preserveIds && $id !== $entry->id ) {
			if ( $this->isUsed( $entry->id ) ) {
				throw new RemoteIdCollision( 'log', $entry->id );
			}

			$fields = [ 'logging' => 'log_id', 'log_search' => 'ls_log_id', 'change_tag' => 'ct_log_id' ];
			foreach ( $fields as $table => $field ) {
				$dbw->newUpdateQueryBuilder()
					->update( $table )
					->set( [ $field => $entry->id ] )
					->where( [ $field => $id ] )
					->caller( __METHOD__ )
					->execute();
			}

			return $entry->id;
		}

		return $id;
	}

	private function isUsed( int $id ): bool {
		return (bool)$this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( 'log_id' )
			->from( 'logging' )
			->where( [ 'log_id' => $id ] )
			->caller( __METHOD__ )
			->fetchField();
	}
}
