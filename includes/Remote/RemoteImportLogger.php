<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\Message\Message;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Miraheze\RequestImport\Request\RequestManager;
use function preg_replace;

/**
 * Puts a line in the import log of each page that edits were imported to, with the wiki that they are from, as is done
 * for the pages of an import with Special:Import. That is how someone who reads the history of a page, where the edits
 * have the names of their authors only, can find out where they were made.
 */
class RemoteImportLogger {

	private ?User $performer = null;

	/**
	 * The address of the imported wiki, as a person would write it, which is the address of its API without the
	 * name of the script.
	 */
	public static function getSourceUrl( string $apiUrl ): string {
		return (string)preg_replace( '/api\.php$/', '', $apiUrl );
	}

	/**
	 * @param Title $title The page that the edits were added to.
	 * @param int $revisions How many edits were added.
	 * @param int $requestId
	 * @param string $apiUrl The address of the API of the imported wiki.
	 */
	public function log( Title $title, int $revisions, int $requestId, string $apiUrl ): void {
		$this->performer ??= User::newSystemUser( RequestManager::EXTENSION_USER, [ 'steal' => true ] );
		if ( $this->performer === null || $revisions < 1 ) {
			return;
		}

		$entry = new ManualLogEntry( 'import', 'interwiki' );
		$entry->setPerformer( $this->performer );
		$entry->setTarget( $title );
		$entry->setComment(
			Message::newFromKey( 'requestimport-import-log-reason', (string)$requestId )->inContentLanguage()->text()
		);

		// The numbers of these are what the message of the log of the wiki has for the details of an import.
		$entry->setParameters( [
			'4:number:count' => $revisions,
			'5::source' => self::getSourceUrl( $apiUrl ),
		] );

		// It is not put in the recent changes, as an import adds one for each page.
		$entry->insert();
	}
}
