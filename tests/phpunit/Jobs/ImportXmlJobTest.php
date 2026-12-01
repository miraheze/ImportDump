<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Jobs;

use MediaWiki\MainConfigNames;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Jobs\ImportXmlJob;
use Miraheze\RequestImport\Jobs\NotifyRequestJob;
use Miraheze\RequestImport\Progress\ImportHeartbeat;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStage;
use Miraheze\RequestImport\Request\RequestStatus;
use RuntimeException;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\TestingAccessWrapper;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use function array_column;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function file_put_contents;
use function wfTempDir;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Jobs\ImportXmlJob
 */
class ImportXmlJobTest extends MediaWikiIntegrationTestCase {

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			MainConfigNames::VirtualDomainsMapping => [
				'virtual-interwiki' => [ 'db' => WikiMap::getCurrentWikiId() ],
				'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
			],
			ConfigNames::StalledImportHours => 6,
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
				'request_actor' => $this->getTestUser()->getUser()->getActorId(),
				'request_timestamp' => $dbw->timestamp( ConvertibleTimestamp::now() ),
			] )
			->caller( __METHOD__ )
			->execute();

		return $dbw->insertId();
	}

	private function newJob( int $requestID ): ImportXmlJob {
		$job = $this->getServiceContainer()->getJobFactory()->newJob( ImportXmlJob::JOB_NAME, [
			'requestid' => $requestID,
			'username' => $this->getTestUser()->getUser()->getName(),
		] );

		$this->assertInstanceOf( ImportXmlJob::class, $job );
		return $job;
	}

	private function getRequestManager( int $id ): RequestManager {
		$manager = $this->getServiceContainer()->getService( 'RequestImport.RequestManager' );
		'@phan-var RequestManager $manager';
		$manager->loadFromID( $id );
		return $manager;
	}

	private function getHeartbeat(): ImportHeartbeat {
		$heartbeat = $this->getServiceContainer()->getService( 'RequestImport.Heartbeat' );
		'@phan-var ImportHeartbeat $heartbeat';
		return $heartbeat;
	}

	/**
	 * @return array[] The params of every queued notification, in queue order.
	 */
	private function popNotifications(): array {
		$queue = $this->getServiceContainer()->getJobQueueGroup()
			->get( NotifyRequestJob::JOB_NAME );

		$notifications = [];
		for ( $job = $queue->pop(); $job; $job = $queue->pop() ) {
			$notifications[] = $job->getParams();
		}

		return $notifications;
	}

	/**
	 * @param array[] $notifications
	 * @return RequestStatus[]
	 */
	private function getStatuses( array $notifications ): array {
		return array_map( RequestStatus::from( ... ), array_column( $notifications, 'status' ) );
	}

	private function writeEmptyDump( string $filePath ): void {
		file_put_contents( $filePath,
			'<mediawiki xmlns="http://www.mediawiki.org/xml/export-0.11/" version="0.11" xml:lang="en">' .
			'<siteinfo><sitename>Test</sitename></siteinfo></mediawiki>'
		);
	}

	public function testRunReportsFailureWhenFileFetchThrows(): void {
		$this->setTemporaryHook( 'RequestImportXmlGetFile',
			static function (): never {
				throw new RuntimeException( 'Download failed' );
			}
		);

		$id = $this->addRequest();
		$job = $this->newJob( $id );

		$this->assertTrue( $job->run() );

		$notifications = $this->popNotifications();
		$this->assertSame( [ RequestStatus::Failed ], $this->getStatuses( $notifications ) );
		$this->assertStringContainsString( 'Download failed', $notifications[0]['joberror'] );
		$this->assertFalse( $this->getHeartbeat()->isAlive( $id ) );
	}

	public function testGetImportSourceReportsFailureWhenSourceIsMissing(): void {
		$id = $this->addRequest();
		$job = $this->newJob( $id );

		$this->assertTrue( $job->run() );
		$this->assertStringContainsString( 'Import source', $job->getLastError() );

		$notifications = $this->popNotifications();
		$this->assertSame( [ RequestStatus::Failed ], $this->getStatuses( $notifications ) );
		$this->assertStringContainsString( 'Import source', $notifications[0]['joberror'] );
		$this->assertFalse( $this->getHeartbeat()->isAlive( $id ) );
	}

	public function testRunCompletesEmptyDump(): void {
		$this->overrideConfigValue( MainConfigNames::DisableSearchUpdate, true );
		// The maintenance scripts print their progress.
		$this->expectOutputRegex( '/Done/' );

		$this->setTemporaryHook( 'RequestImportXmlGetFile', $this->writeEmptyDump( ... ) );

		$id = $this->addRequest();
		$path = wfTempDir() . '/' . $this->getRequestManager( $id )->getFileName();

		$this->assertTrue( $this->newJob( $id )->run() );

		$notifications = $this->popNotifications();
		$this->assertSame(
			[ RequestStatus::InProgress, RequestStatus::Complete ],
			$this->getStatuses( $notifications )
		);

		$this->assertSame( '', $notifications[1]['joberror'] );
		$this->assertSame( $id, $notifications[1]['requestid'] );
		$this->assertSame( RequestStage::Counts, $this->getRequestManager( $id )->getStage() );
		$this->assertFileDoesNotExist( $path );
		$this->assertFalse( $this->getHeartbeat()->isAlive( $id ) );
	}

	public function testRunUsesTheConfiguredTempDirectory(): void {
		$this->overrideConfigValue( MainConfigNames::DisableSearchUpdate, true );
		$this->expectOutputRegex( '/Done/' );

		$directory = $this->getNewTempDirectory() . '/requestimport';
		$this->overrideConfigValue( ConfigNames::TempDirectory, $directory );

		$given = null;
		$this->setTemporaryHook( 'RequestImportXmlGetFile',
			function ( string $filePath ) use ( &$given ): void {
				$given = $filePath;
				$this->writeEmptyDump( $filePath );
			}
		);

		$id = $this->addRequest();
		$this->assertTrue( $this->newJob( $id )->run() );

		$this->assertSame( $directory . '/' . $this->getRequestManager( $id )->getFileName(), $given );
	}

	public function testStagesAreCommittedWithTheTicketTakenBeforeAnyWrites(): void {
		$this->overrideConfigValue( MainConfigNames::DisableSearchUpdate, true );
		$this->expectOutputRegex( '/Done/' );
		$this->setTemporaryHook( 'RequestImportXmlGetFile', $this->writeEmptyDump( ... ) );

		$id = $this->addRequest();
		$services = $this->getServiceContainer();
		$real = $services->getConnectionProvider();

		// Once changes are pending, a ticket can no longer be taken, and nothing is committed without one.
		$tickets = 0;
		$committed = [];
		$provider = $this->createMock( IConnectionProvider::class );
		$provider->method( 'getEmptyTransactionTicket' )->willReturnCallback(
			static function () use ( &$tickets ): ?string {
				return ++$tickets === 1 ? 'ticket' : null;
			}
		);
		$provider->method( 'commitAndWaitForReplication' )->willReturnCallback(
			/** @param string $fname @phan-unused-param */
			static function ( string $fname, mixed $ticket ) use ( &$committed ): bool {
				$committed[] = $ticket;
				return $ticket === 'ticket';
			}
		);

		$provider->method( 'getPrimaryDatabase' )->willReturnCallback( $real->getPrimaryDatabase( ... ) );
		$provider->method( 'getReplicaDatabase' )->willReturnCallback( $real->getReplicaDatabase( ... ) );

		$config = $services->getService( 'RequestImport.Config' );
		$heartbeat = $services->getService( 'RequestImport.Heartbeat' );
		$hookRunner = $services->getService( 'RequestImport.HookRunner' );
		$job = new ImportXmlJob(
			[ 'requestid' => $id, 'username' => $this->getTestUser()->getUser()->getName() ],
			$provider,
			$config,
			$heartbeat,
			$hookRunner,
			$services->getService( 'RequestImport.RemoteImporter' ),
			$this->getRequestManager( $id ),
			$services->getJobQueueGroupFactory(),
			$services->getLinkCache(),
			$services->getWikiImporterFactory()
		);

		$this->assertTrue( $job->run() );
		$this->assertSame( 1, $tickets );
		$this->assertGreaterThan( 2, count( $committed ) );
		$this->assertSame( [ 'ticket' ], array_values( array_unique( $committed ) ) );
	}

	public function testRunFailureBeforeImportLeavesDownloadStage(): void {
		$id = $this->addRequest();

		$this->assertTrue( $this->newJob( $id )->run() );
		$this->assertSame( [ RequestStatus::Failed ], $this->getStatuses( $this->popNotifications() ) );
		$this->assertSame( RequestStage::Download, $this->getRequestManager( $id )->getStage() );
	}

	public function testRunResumesAtTheCountsStageWithoutFetchingFile(): void {
		$this->overrideConfigValue( MainConfigNames::DisableSearchUpdate, true );
		// Only the stages from the counts stage onwards run, so recent changes is not rebuilt.
		$this->expectOutputRegex( '/\A(?!.*Rebuilding).*Counting articles/s' );

		$fileRequested = false;
		$this->setTemporaryHook( 'RequestImportXmlGetFile',
			static function () use ( &$fileRequested ): void {
				$fileRequested = true;
			}
		);

		$id = $this->addRequest();
		$this->getRequestManager( $id )->setStage( RequestStage::Counts );

		$this->assertTrue( $this->newJob( $id )->run() );

		$this->assertFalse( $fileRequested );
		$this->assertSame(
			[ RequestStatus::InProgress, RequestStatus::Complete ],
			$this->getStatuses( $this->popNotifications() )
		);
	}

	/** @dataProvider provideChunkSizes */
	public function testRefreshLinksCoversEveryPageAcrossChunks( int $chunkSize ): void {
		$this->overrideConfigValue( MainConfigNames::DisableSearchUpdate, true );
		// The maintenance scripts print their progress.
		$this->expectOutputRegex( '/Done/' );

		$pageIds = [];
		for ( $i = 1; $i <= 5; $i++ ) {
			$status = $this->editPage( "RefreshLinksChunk$i", "[[RefreshLinksTarget$i]]" );
			$pageIds[] = $status->getNewRevision()->getPageId();
		}

		$dbw = $this->getDb();
		$caller = __METHOD__;
		$getLinkedPages = static fn (): array => $dbw->newSelectQueryBuilder()
			->select( 'pl_from' )
			->from( 'pagelinks' )
			->where( [ 'pl_from' => $pageIds ] )
			->caller( $caller )
			->fetchFieldValues();

		$this->assertEqualsCanonicalizing( $pageIds, array_map( 'intval', $getLinkedPages() ) );

		$dbw->newDeleteQueryBuilder()
			->deleteFrom( 'pagelinks' )
			->where( [ 'pl_from' => $pageIds ] )
			->caller( __METHOD__ )
			->execute();

		$this->assertSame( [], $getLinkedPages() );

		$this->setTemporaryHook( 'RequestImportXmlGetFile', $this->writeEmptyDump( ... ) );

		$id = $this->addRequest();
		$job = $this->newJob( $id );
		TestingAccessWrapper::newFromObject( $job )->refreshLinksChunkSize = $chunkSize;
		$this->assertTrue( $job->run() );

		$this->assertEqualsCanonicalizing( $pageIds, array_map( 'intval', $getLinkedPages() ) );
		$this->assertSame(
			[ RequestStatus::InProgress, RequestStatus::Complete ],
			$this->getStatuses( $this->popNotifications() )
		);

		$progress = $this->getServiceContainer()->getService( 'RequestImport.ImportProgress' );
		'@phan-var \Miraheze\RequestImport\Progress\ImportProgress $progress';
		$total = (int)$dbw->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'page' )
			->caller( __METHOD__ )
			->fetchField();

		$this->assertSame(
			[ 'stage' => RequestStage::RefreshLinks->value, 'percent' => 100, 'done' => $total, 'total' => $total ],
			$progress->get( $id )
		);
	}

	public static function provideChunkSizes(): array {
		return [
			'one page per chunk' => [ 1 ],
			'two pages per chunk' => [ 2 ],
			'three pages per chunk' => [ 3 ],
			'single chunk' => [ 1000 ],
		];
	}

	public function testCleanupRemovesTemporaryFile(): void {
		$id = $this->addRequest();
		$path = wfTempDir() . '/' . $this->getRequestManager( $id )->getFileName();

		$this->setTemporaryHook( 'RequestImportXmlGetFile', static function ( string $filePath ): void {
			file_put_contents( $filePath, 'not xml' );
		} );

		$this->newJob( $id )->run();
		$this->assertFileDoesNotExist( $path );
	}

	public function testRunSkipsCompletedRequest(): void {
		$id = $this->addRequest();
		$this->getRequestManager( $id )->setStatus( RequestStatus::Complete );

		$this->assertTrue( $this->newJob( $id )->run() );
		$this->assertSame( [], $this->popNotifications() );
	}
}
