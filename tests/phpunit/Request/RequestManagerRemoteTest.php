<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Request;

use MediaWiki\MainConfigNames;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Jobs\ImportRemoteJob;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStage;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use Miraheze\RequestImport\Tests\IsolatesManageWikiTrait;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Request\RequestManager
 */
class RequestManagerRemoteTest extends MediaWikiIntegrationTestCase {

	use IsolatesManageWikiTrait;

	protected function setUp(): void {
		parent::setUp();
		$this->isolateFromManageWiki();

		$this->overrideConfigValues( [
			MainConfigNames::LocalDatabases => [ WikiMap::getCurrentWikiId() ],
			MainConfigNames::VirtualDomainsMapping => [
				'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
			],
		] );
	}

	private function addRequest( RequestType $type, int $ageInDays ): RequestManager {
		return $this->addRequestWithStatus( $type, $ageInDays, RequestStatus::Pending );
	}

	private function addRequestWithStatus( RequestType $type, int $ageInDays, RequestStatus $status ): RequestManager {
		$dbw = $this->getServiceContainer()->getConnectionProvider()
			->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_requests' )
			->row( [
				'request_source' => 'https://example.org/w/api.php',
				'request_target' => WikiMap::getCurrentWikiId(),
				'request_reason' => 'test',
				'request_status' => $status->value,
				'request_type' => $type->value,
				'request_actor' => $this->getTestUser()->getUser()->getActorId(),
				'request_timestamp' => $dbw->timestamp(
					(int)ConvertibleTimestamp::now( TimestampFormat::UNIX ) - $ageInDays * 86400
				),
			] )
			->caller( __METHOD__ )
			->execute();

		$manager = $this->getServiceContainer()->getService( 'RequestImport.RequestManager' );
		'@phan-var \Miraheze\RequestImport\Request\RequestManager $manager';
		$manager->loadFromID( $dbw->insertId() );
		return $manager;
	}

	public function testRequestHasNoFileToExpire(): void {
		$this->overrideConfigValue( ConfigNames::FileExpiryDays, [ 'declined' => 30 ] );
		$manager = $this->addRequestWithStatus( RequestType::Remote, 400, RequestStatus::Declined );

		$this->assertSame( RequestType::Remote, $manager->getType() );
		$this->assertTrue( $manager->isPastFileExpiry() );
		$this->assertFalse( $manager->fileExists() );
		$this->assertFalse( $manager->hasFileExpired() );
		$this->assertTrue( $manager->deleteFile() );
		$this->assertSame( 0, $manager->getFileSize() );
	}

	public function testRequestHasNoCommands(): void {
		$manager = $this->addRequest( RequestType::Remote, 0 );

		$this->assertSame( '', $manager->getCommand() );
		$this->assertSame( [], $manager->getRemainingCommands() );
	}

	public function testRequestWithoutAWikiHasNoRemoteDetails(): void {
		$this->assertNull( $this->addRequest( RequestType::Remote, 0 )->getRemoteRequest() );
		$this->assertNull( $this->addRequest( RequestType::Xml, 0 )->getRemoteRequest() );
	}

	public function testRequestStartsTheImportJob(): void {
		$manager = $this->addRequest( RequestType::Remote, 0 );
		$manager->executeJob( 'Importer' );

		$job = $this->getServiceContainer()->getJobQueueGroup()->get( ImportRemoteJob::JOB_NAME )->pop();

		$this->assertInstanceOf( ImportRemoteJob::class, $job );
		$this->assertSame( 'Importer', $job->getParams()['username'] );
	}

	public function testPagesAreThereOnceTheWikiIsBeingRead(): void {
		$manager = $this->addRequest( RequestType::Remote, 0 );
		$this->assertFalse( $manager->hasImported() );

		$manager->setStage( RequestStage::Download );
		$this->assertFalse( $manager->hasImported() );

		$manager->setStage( RequestStage::Import );
		$this->assertTrue( $manager->hasImported() );
	}
}
