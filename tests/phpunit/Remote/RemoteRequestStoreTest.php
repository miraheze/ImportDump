<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\MainConfigNames;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteRequestStore;
use Miraheze\RequestImport\Remote\RemoteWikiInfo;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use function str_repeat;
use function strlen;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteRequestStore
 */
class RemoteRequestStoreTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValue( MainConfigNames::VirtualDomainsMapping, [
			'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
		] );
	}

	private function getStore(): RemoteRequestStore {
		$store = $this->getServiceContainer()->getService( 'RequestImport.RemoteRequestStore' );
		'@phan-var RemoteRequestStore $store';
		return $store;
	}

	private function addRequest(): int {
		$dbw = $this->getServiceContainer()->getConnectionProvider()
			->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_requests' )
			->row( [
				'request_source' => 'https://example.org',
				'request_target' => 'requestimporttest',
				'request_reason' => 'test',
				'request_status' => RequestStatus::Pending->value,
				'request_type' => RequestType::Remote->value,
				'request_actor' => $this->getTestUser()->getUser()->getActorId(),
				'request_timestamp' => $dbw->timestamp(),
			] )
			->caller( __METHOD__ )
			->execute();

		return $dbw->insertId();
	}

	private function newInfo( string $siteName, string $rightsUrl ): RemoteWikiInfo {
		return new RemoteWikiInfo(
			'https://example.org/w/api.php', $siteName, 'MediaWiki 1.43.0', 'en',
			'CC BY-SA 4.0', $rightsUrl, 12, 340, 5, [], []
		);
	}

	public function testWhatWasInsertedIsRead(): void {
		$id = $this->addRequest();
		$options = RemoteImportOptions::fromArray( [ 'deleted' => true, 'logs' => true ] );

		$this->getStore()->insert(
			$this->getDb(),
			$id,
			$this->newInfo( 'Example', 'https://creativecommons.org/licenses/by-sa/4.0/' ),
			$options,
			[ 'editinterface' => [ 'MediaWiki:Sidebar' ], 'editsitejs' => [ 'MediaWiki:Common.js' ] ]
		);

		$remote = $this->getStore()->get( $id );
		$this->assertNotNull( $remote );
		$this->assertSame( $id, $remote->requestId );
		$this->assertSame( 'https://example.org/w/api.php', $remote->apiUrl );
		$this->assertSame( 'Example', $remote->siteName );
		$this->assertSame( 'https://creativecommons.org/licenses/by-sa/4.0/', $remote->licenseUrl );
		$this->assertSame( 'CC BY-SA 4.0', $remote->licenseText );
		$this->assertSame( 12, $remote->pages );
		$this->assertSame( 340, $remote->revisions );
		$this->assertSame( 5, $remote->files );
		$this->assertEquals( $options, $remote->options );
		$this->assertSame(
			[ 'editinterface' => [ 'MediaWiki:Sidebar' ], 'editsitejs' => [ 'MediaWiki:Common.js' ] ],
			$remote->rights
		);
	}

	public function testRequestWithoutRightsHasNone(): void {
		$id = $this->addRequest();
		$this->getStore()->insert(
			$this->getDb(),
			$id,
			$this->newInfo( 'Example', 'https://example.org/' ),
			RemoteImportOptions::none(),
			[]
		);

		$this->assertSame( [], $this->getStore()->get( $id )?->rights );
	}

	public function testRequestWithoutAWikiIsNull(): void {
		$this->assertNull( $this->getStore()->get( $this->addRequest() ) );
	}

	public function testLongNamesAreCutToFit(): void {
		$id = $this->addRequest();
		$this->getStore()->insert(
			$this->getDb(),
			$id,
			$this->newInfo( str_repeat( 'é', 200 ), 'https://example.org/' . str_repeat( 'a', 300 ) ),
			RemoteImportOptions::none(),
			[]
		);

		$remote = $this->getStore()->get( $id );
		$this->assertNotNull( $remote );
		$this->assertLessThanOrEqual( RemoteRequestStore::MAX_LENGTH, strlen( $remote->siteName ) );
		$this->assertLessThanOrEqual( RemoteRequestStore::MAX_LENGTH, strlen( $remote->licenseUrl ) );
	}
}
