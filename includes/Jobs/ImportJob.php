<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Jobs;

use InitEditCount;
use MediaWiki\Config\Config;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\SiteStatsUpdate;
use MediaWiki\Exception\MWExceptionHandler;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Maintenance\FakeMaintenance;
use MediaWiki\SiteStats\SiteStatsInit;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Progress\ImportHeartbeat;
use Miraheze\RequestImport\Progress\RefreshLinksWithProgress;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStage;
use Miraheze\RequestImport\Request\RequestStatus;
use RebuildRecentchanges;
use RebuildTextIndex;
use Throwable;
use UpdateArticleCount;
use Wikimedia\Rdbms\IConnectionProvider;
use function array_diff_key;
use function date;
use function error_get_last;
use function get_class;
use function gethostname;
use function getmypid;
use function intdiv;
use function json_encode;
use function max;
use function min;
use function register_shutdown_function;
use function sprintf;
use function str_repeat;
use function time;
use const E_COMPILE_ERROR;
use const E_CORE_ERROR;
use const E_ERROR;
use const E_PARSE;
use const E_RECOVERABLE_ERROR;
use const E_USER_ERROR;
use const PHP_SAPI;

abstract class ImportJob extends Job {

	private const int HEARTBEAT_INTERVAL = 60;
	private const int LOCK_WAIT = 30;
	private const int LOCK_RETRY = 60;
	private const int LOCK_ATTEMPTS = 180;
	private const int MEMORY_RESERVE = 2097152;
	private const int FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR |
		E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	protected readonly int $requestID;
	protected readonly string $username;

	protected string $jobError = '';

	protected bool $running = false;
	protected RequestStage $startStage = RequestStage::Download;

	/** Taken before anything is written, as it cannot be taken once changes are pending. */
	protected mixed $ticket = null;

	private readonly MessageLocalizer $messageLocalizer;

	private int $lastBeat = 0;
	private int $refreshLinksChunkSize = 1000;

	/**
	 * @param string $jobName
	 * @param array<string, mixed> $params
	 * @param IConnectionProvider $connectionProvider
	 * @param Config $config
	 * @param ImportHeartbeat $heartbeat
	 * @param RequestManager $requestManager
	 * @param JobQueueGroupFactory $jobQueueGroupFactory
	 */
	public function __construct(
		string $jobName,
		array $params,
		protected readonly IConnectionProvider $connectionProvider,
		protected readonly Config $config,
		private readonly ImportHeartbeat $heartbeat,
		protected readonly RequestManager $requestManager,
		protected readonly JobQueueGroupFactory $jobQueueGroupFactory,
	) {
		parent::__construct( $jobName, $params );

		$this->requestID = $params['requestid'];
		$this->username = $params['username'];

		$this->messageLocalizer = RequestContext::getMain();
		$this->executionFlags |= self::JOB_NO_EXPLICIT_TRX_ROUND;
	}

	/**
	 * Brings the pages into the wiki, which is the part of an import that differs between the kinds of imports.
	 * It tells the request that the import is in progress once it is known that it can go on.
	 *
	 * @return bool False if the import cannot go on, as the request was told that it failed.
	 */
	abstract protected function import(): bool;

	/**
	 * Gives a job the chance to handle what stopped it without it being a failure.
	 *
	 * @param Throwable $t What stopped the job. @phan-unused-param
	 * @return bool Whether it was handled, which leaves the request as it is.
	 */
	protected function handleInterruption( Throwable $t ): bool {
		return false;
	}

	/** What a job leaves behind when it ends. */
	protected function cleanup(): void {
		$this->running = false;
		$this->heartbeat->clear( $this->requestID );
	}

	/** @inheritDoc */
	public function run(): true {
		// Only one job can import into a wiki at a time. Two imports into the same wiki write to the same pages
		// and wait for each other's locks until one fails. That also happens when the queue gives the same job to
		// a second runner. A job that has to wait is queued again. The lock belongs to the connection, so it is
		// let go if the process dies.
		$this->requestManager->loadFromID( $this->requestID );
		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$lockName = 'RequestImport-import-' . $this->requestManager->getTarget();
		if ( !$dbw->lock( $lockName, __METHOD__, self::LOCK_WAIT ) ) {
			$attempts = (int)( $this->params['lockAttempts'] ?? 0 );
			LoggerFactory::getInstance( 'RequestImport' )->warning(
				'Import request {id} waits as another import into {target} is running.',
				[ 'id' => $this->requestID, 'target' => $this->requestManager->getTarget() ]
			);

			if ( $attempts < self::LOCK_ATTEMPTS ) {
				$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
					new JobSpecification(
						$this->getType(),
						[
							'jobReleaseTimestamp' => time() + self::LOCK_RETRY,
							'lockAttempts' => $attempts + 1,
						] + $this->params
					)
				);
			}

			return true;
		}

		try {
			return $this->runLocked();
		} finally {
			$dbw->unlock( $lockName, __METHOD__ );
		}
	}

	private function runLocked(): true {
		$this->requestManager->loadFromID( $this->requestID );
		if ( $this->requestManager->getStatus() === RequestStatus::Complete ) {
			// Don't rerun a job that is already completed.
			return true;
		}

		$this->ticket = $this->connectionProvider->getEmptyTransactionTicket( __METHOD__ );
		$this->startStage = $this->requestManager->getStage() ?? RequestStage::Download;

		$this->running = true;
		$this->registerShutdownHandler();
		$this->beat( force: true );

		// Says what is running this job, so that two jobs for one request can be told apart in the output.
		$this->requestManager->appendImportOutput( 0, sprintf(
			"Job started: process %d on %s (%s) at %s, with %s.\n",
			getmypid(),
			gethostname(),
			PHP_SAPI,
			date( 'H:i:s' ),
			json_encode( array_diff_key( $this->params, [ 'username' => true ] ) )
		) );

		try {
			if ( !$this->import() ) {
				return true;
			}

			$this->updateSiteStats();
			$this->runMaintenanceScripts();
		} catch ( Throwable $t ) {
			if ( $this->handleInterruption( $t ) ) {
				return true;
			}

			// We want to handle any potential errors gracefully.
			MWExceptionHandler::rollbackPrimaryChangesAndLog( $t );
			$this->jobError = $this->getLogMessage( $t );
			$this->notifyFailed();
			return true;
		} finally {
			$this->cleanup();
		}

		$this->queueNotification( RequestStatus::Complete, '' );
		return true;
	}

	private function updateSiteStats(): void {
		if ( !$this->enterStage( RequestStage::SiteStats ) ) {
			return;
		}

		$siteStatsInit = new SiteStatsInit();
		$siteStatsInit->refresh();

		SiteStatsUpdate::cacheUpdate( $this->connectionProvider->getPrimaryDatabase() );
	}

	private function runMaintenanceScripts(): void {
		$maintenance = new FakeMaintenance;

		$this->rebuildTextIndex( $maintenance );
		$this->rebuildRecentChanges( $maintenance );
		$this->refreshLinks( $maintenance );
		$this->updateCounts( $maintenance );
	}

	private function rebuildTextIndex( FakeMaintenance $maintenance ): void {
		if (
			$this->config->get( MainConfigNames::DisableSearchUpdate ) ||
			!$this->enterStage( RequestStage::TextIndex )
		) {
			return;
		}

		$rebuildText = $maintenance->createChild( RebuildTextIndex::class );
		$rebuildText->execute();
		$this->beat( force: true );
	}

	private function rebuildRecentChanges( FakeMaintenance $maintenance ): void {
		if ( !$this->enterStage( RequestStage::RecentChanges ) ) {
			return;
		}

		$rebuildRC = $maintenance->createChild( RebuildRecentchanges::class );
		$rebuildRC->execute();
		$this->beat( force: true );
	}

	private function refreshLinks( FakeMaintenance $maintenance ): void {
		if ( !$this->enterStage( RequestStage::RefreshLinks ) ) {
			return;
		}

		$dbr = $this->connectionProvider->getReplicaDatabase();

		$total = $dbr->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'page' )
			->caller( __METHOD__ )
			->fetchField();

		$total = (int)$total;
		$batches = 0;

		// The first batch can take minutes, so the bar starts at zero instead of looking like nothing is known.
		if ( $total > 0 ) {
			$this->requestManager->setImportPercent( 0, 0, $total );
		}

		// Run in page ID ranges so we can beat between them. RefreshLinks can
		// take a long time to run so we need to check if its still running.
		$start = null;
		do {
			$next = $dbr->newSelectQueryBuilder()
				->select( 'page_id' )
				->from( 'page' )
				->where( $dbr->expr( 'page_id', '>=', $start ?? 0 ) )
				->orderBy( 'page_id' )
				->offset( $this->refreshLinksChunkSize )
				->caller( __METHOD__ )
				->fetchField();

			$refreshLinks = $maintenance->createChild( RefreshLinksWithProgress::class );
			'@phan-var RefreshLinksWithProgress $refreshLinks';
			$offset = $batches * $this->refreshLinksChunkSize;
			$refreshLinks->setPagesCallback( function ( int $pages ) use ( $offset, $total ): void {
				$this->beat( force: false );

				$done = min( $total, $offset + $pages );
				$percent = min( 99, intdiv( $done * 100, max( 1, $total ) ) );
				$this->requestManager->setImportPercent( $percent, $done, $total );
			} );

			if ( $start !== null ) {
				$refreshLinks->setArg( 0, (string)$start );
			}

			if ( $next !== false ) {
				$refreshLinks->setOption( 'e', (string)( (int)$next - 1 ) );
			}

			$refreshLinks->execute();
			$this->beat( force: true );

			$batches++;
			if ( $total > 0 ) {
				$done = $next === false ? $total : min( $total, $batches * $this->refreshLinksChunkSize );
				$this->requestManager->setImportPercent(
					$next === false ? 100 : min( 99, intdiv( $done * 100, $total ) ),
					$done,
					$total
				);
			}

			$start = $next === false ? null : (int)$next;
		} while ( $start !== null );
	}

	private function updateCounts( FakeMaintenance $maintenance ): void {
		if ( !$this->enterStage( RequestStage::Counts ) ) {
			return;
		}

		$initEditCount = $maintenance->createChild( InitEditCount::class );
		$initEditCount->execute();

		$updateArticleCount = $maintenance->createChild( UpdateArticleCount::class );
		$updateArticleCount->setOption( 'update', true );
		$updateArticleCount->execute();
	}

	protected function enterStage( RequestStage $stage ): bool {
		if ( $stage->getPosition() < $this->startStage->getPosition() ) {
			return false;
		}

		// Save the stage now. Otherwise this job keeps the request locked until it ends,
		// and the notify jobs cannot update the request while the import runs.
		$this->requestManager->setStage( $stage );
		$this->connectionProvider->commitAndWaitForReplication( __METHOD__, $this->ticket );

		return true;
	}

	protected function beat( bool $force ): void {
		$now = time();
		if ( !$force && $now - $this->lastBeat < self::HEARTBEAT_INTERVAL ) {
			return;
		}

		$this->lastBeat = $now;

		$hours = $this->config->get( ConfigNames::StalledImportHours );
		$ttl = max( 1, (int)( $hours ?: 24 ) ) * 3600;

		$this->heartbeat->beat( $this->requestID, $ttl );
	}

	private function registerShutdownHandler(): void {
		$reserve = str_repeat( ' ', self::MEMORY_RESERVE );

		register_shutdown_function( function () use ( &$reserve ): void {
			if ( !$this->running ) {
				return;
			}

			$this->running = false;
			$reserve = null;

			$error = error_get_last();
			$this->jobError = $error !== null && ( $error['type'] & self::FATAL_ERRORS ) ?
				'Fatal error: ' . $error['message'] :
				'The import job was stopped before it finished.';

			try {
				$this->notifyFailed();
			} catch ( Throwable ) {
				// Nothing else can be done during shutdown.
			}
		} );
	}

	protected function notifyFailed(): void {
		$status = $this->requestManager->hasImported() ? RequestStatus::Partial : RequestStatus::Failed;
		$this->queueNotification( $status, $this->jobError );
	}

	protected function queueNotification( RequestStatus $status, string $error ): void {
		$this->jobQueueGroupFactory->makeJobQueueGroup( $this->getLoggingWiki() )->push(
			new JobSpecification(
				NotifyRequestJob::JOB_NAME,
				[
					'joberror' => $error,
					'requestid' => $this->requestID,
					'status' => $status->value,
					'username' => $this->username,
				]
			)
		);
	}

	private function getLogMessage( Throwable $t ): string {
		// This is the request ID from Telemetry.
		$requestId = $this->getRequestId();
		$type = get_class( $t );
		$message = $t->getMessage();

		return "[$requestId]   $type: $message";
	}

	protected function getLoggingWiki(): string {
		$dbr = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN );
		return $dbr->getDomainID();
	}

	public function allowRetries(): false {
		return false;
	}
}
