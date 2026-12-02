<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Jobs;

use MediaWiki\MainConfigNames;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Jobs\ImportRemoteJob;
use Miraheze\RequestImport\Jobs\NotifyRequestJob;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use function array_column;
use function array_map;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Jobs\ImportRemoteJob
 * @covers \Miraheze\RequestImport\Jobs\ImportJob
 */
class ImportRemoteJobTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValue( MainConfigNames::VirtualDomainsMapping, [
			'virtual-interwiki' => [ 'db' => WikiMap::getCurrentWikiId() ],
			'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
		] );
	}

	private function addRequest(): int {
		$dbw = $this->getServiceContainer()->getConnectionProvider()
			->getPrimaryDatabase( 'virtual-requestimport' );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_requests' )
			->row( [
				'request_source' => 'https://requestimporttest.com',
				'request_target' => WikiMap::getCurrentWikiId(),
				'request_reason' => 'test',
				'request_status' => RequestStatus::Starting->value,
				'request_type' => RequestType::Remote->value,
				'request_actor' => $this->getTestUser()->getUser()->getActorId(),
				'request_timestamp' => $dbw->timestamp( ConvertibleTimestamp::now() ),
			] )
			->caller( __METHOD__ )
			->execute();

		return $dbw->insertId();
	}

	private function newJob( int $requestID ): ImportRemoteJob {
		$job = $this->getServiceContainer()->getJobFactory()->newJob( ImportRemoteJob::JOB_NAME, [
			'requestid' => $requestID,
			'username' => $this->getTestUser()->getUser()->getName(),
		] );

		$this->assertInstanceOf( ImportRemoteJob::class, $job );
		return $job;
	}

	public function testRequestWithoutAWikiFails(): void {
		$id = $this->addRequest();

		$this->assertTrue( $this->newJob( $id )->run() );

		$queue = $this->getServiceContainer()->getJobQueueGroup()->get( NotifyRequestJob::JOB_NAME );
		$statuses = [];
		for ( $job = $queue->pop(); $job; $job = $queue->pop() ) {
			$statuses[] = $job->getParams();
		}

		$this->assertSame(
			[ RequestStatus::InProgress, RequestStatus::Failed ],
			array_map( RequestStatus::from( ... ), array_column( $statuses, 'status' ) )
		);
	}

	public function testCompletedRequestIsLeftAlone(): void {
		$id = $this->addRequest();
		$manager = $this->getServiceContainer()->getService( 'RequestImport.RequestManager' );
		'@phan-var \Miraheze\RequestImport\Request\RequestManager $manager';
		$manager->loadFromID( $id );
		$manager->setStatus( RequestStatus::Complete );

		$this->assertTrue( $this->newJob( $id )->run() );
		$this->assertSame(
			0,
			$this->getServiceContainer()->getJobQueueGroup()->get( NotifyRequestJob::JOB_NAME )->getSize()
		);
	}
}
