<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Title\Title;
use MediaWiki\User\ExternalUserNames;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function wfTimestamp;

/** Puts a line of a log of the wiki that is imported into the logs of this wiki, without announcing it. */
class RemoteLogWriter {

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteUserResolver $userResolver,
	) {
	}

	/**
	 * @param Title $title
	 * @param RemoteLogEntry $entry
	 * @param bool $preserveIds Whether the line gets the ID that it has on the imported wiki, if this wiki
	 *  does not use that ID yet.
	 * @param ExternalUserNames $userNames
	 * @return int The ID of the line on this wiki.
	 */
	public function write(
		Title $title,
		RemoteLogEntry $entry,
		bool $preserveIds,
		ExternalUserNames $userNames
	): int {
		$dbw = $this->connectionProvider->getPrimaryDatabase();

		$logEntry = new ManualLogEntry( $entry->type, $entry->action );
		$logEntry->setPerformer( $this->userResolver->resolve( $entry->user, $userNames ) );
		$logEntry->setTarget( $title );
		$logEntry->setTimestamp( wfTimestamp( TimestampFormat::MW, $entry->timestamp ) );
		$logEntry->setComment( $entry->comment );
		$logEntry->setParameters( RemoteLogParams::convert( $entry->type, $entry->action, $entry->params ) );
		$logEntry->addTags( $entry->tags );

		$id = $logEntry->insert( $dbw );

		if ( $preserveIds && $id !== $entry->id && !$this->isUsed( $entry->id ) ) {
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
