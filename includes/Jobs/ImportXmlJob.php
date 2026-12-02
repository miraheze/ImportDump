<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Jobs;

use InitEditCount;
use LogicException;
use MediaWiki\Config\Config;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\SiteStatsUpdate;
use MediaWiki\Exception\MWExceptionHandler;
use MediaWiki\Import\ImportStreamSource;
use MediaWiki\Import\WikiImporterFactory;
use MediaWiki\JobQueue\Job;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Language\MessageLocalizer;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\Maintenance\FakeMaintenance;
use MediaWiki\Page\LinkCache;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\SiteStats\SiteStatsInit;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Hooks\HookRunner;
use Miraheze\RequestImport\Progress\ImportHeartbeat;
use Miraheze\RequestImport\Progress\RefreshLinksWithProgress;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Remote\RemoteImportReport;
use Miraheze\RequestImport\Remote\RemoteNamespacesCreated;
use Miraheze\RequestImport\Remote\RemoteTimeLimitReached;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStage;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use Miraheze\RequestImport\Upload\PageCounter;
use RebuildRecentchanges;
use RebuildTextIndex;
use Throwable;
use UpdateArticleCount;
use Wikimedia\Rdbms\IConnectionProvider;
use function array_diff_key;
use function date;
use function error_get_last;
use function file_exists;
use function gc_collect_cycles;
use function get_class;
use function gethostname;
use function getmypid;
use function implode;
use function ini_get;
use function intdiv;
use function is_dir;
use function json_encode;
use function max;
use function memory_get_peak_usage;
use function memory_get_usage;
use function min;
use function register_shutdown_function;
use function sprintf;
use function str_repeat;
use function time;
use function unlink;
use function wfMkdirParents;
use function wfShorthandToInteger;
use function wfTempDir;
use const E_COMPILE_ERROR;
use const E_CORE_ERROR;
use const E_ERROR;
use const E_PARSE;
use const E_RECOVERABLE_ERROR;
use const E_USER_ERROR;
use const PHP_SAPI;

class ImportXmlJob extends Job {

	public const string JOB_NAME = 'ImportXmlJob';

	private const int HEARTBEAT_INTERVAL = 60;
	private const int LOCK_WAIT = 30;
	private const int LOCK_RETRY = 60;
	private const int LOCK_ATTEMPTS = 180;
	private const int MEMORY_RESERVE = 2097152;
	private const int MEMORY_HANDOVER_PERCENT = 70;
	private const int FATAL_ERRORS = E_ERROR | E_PARSE | E_CORE_ERROR |
		E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR;

	private readonly MessageLocalizer $messageLocalizer;

	private readonly int $requestID;
	private readonly string $username;

	private string $jobError;

	private bool $running = false;
	private int $lastBeat = 0;
	private RequestStage $startStage = RequestStage::Download;

	/** The time that the job stops at, or 0 for no limit. A job that is out of time carries on in a new one. */
	private int $deadline = 0;

	/** Taken before anything is written, as it cannot be taken once changes are pending. */
	private mixed $ticket = null;
	private int $refreshLinksChunkSize = 1000;

	private int $memoryLimit = 0;

	private string $handoverReason = 'the time of the job was used';

	public function __construct(
		array $params,
		private readonly IConnectionProvider $connectionProvider,
		private readonly Config $config,
		private readonly ImportHeartbeat $heartbeat,
		private readonly HookRunner $hookRunner,
		private readonly RemoteImporter $remoteImporter,
		private readonly RequestManager $requestManager,
		private readonly JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly LinkCache $linkCache,
		private readonly WikiImporterFactory $wikiImporterFactory,
	) {
		parent::__construct( self::JOB_NAME, $params );

		$this->requestID = $params['requestid'];
		$this->username = $params['username'];

		$this->messageLocalizer = RequestContext::getMain();
		$this->executionFlags |= self::JOB_NO_EXPLICIT_TRX_ROUND;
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
						self::JOB_NAME,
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
		$directory = $this->getTempDirectory();
		$filePath = $directory . '/' . $this->requestManager->getFileName();

		$isRemote = $this->requestManager->getType() === RequestType::Remote;

		$limit = $this->getTimeLimit();
		$this->deadline = $limit > 0 ? time() + $limit : 0;
		$this->memoryLimit = wfShorthandToInteger( (string)ini_get( 'memory_limit' ), 0 );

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
			$importStreamSource = null;
			if ( !$this->startStage->hasImported() ) {
				$this->enterStage( RequestStage::Download );

				// A wiki that is imported from its address has no file, as its pages are read when they are added.
				if ( !$isRemote ) {
					$this->hookRunner->onRequestImportXmlGetFile( $filePath, $this->requestManager );

					// @phan-suppress-next-line SecurityCheck-PathTraversal False positive
					$importStreamSource = $this->getImportSource( $filePath );
					if ( !$importStreamSource ) {
						return true;
					}
				}
			}

			$this->queueNotification( RequestStatus::InProgress, '' );

			if ( $isRemote && !$this->startStage->hasImported() ) {
				$this->enterStage( RequestStage::Namespaces );
				$this->enterStage( RequestStage::Import );
				$this->importRemotePages();
			} elseif ( $importStreamSource ) {
				$this->enterStage( RequestStage::Import );
				// @phan-suppress-next-line SecurityCheck-PathTraversal False positive
				$this->importPages( $importStreamSource, $filePath );
			}

			$this->updateSiteStats();
			$this->runMaintenanceScripts();
		} catch ( RemoteNamespacesCreated $e ) {
			$this->startAgain( $e );
			return true;
		} catch ( RemoteTimeLimitReached $e ) {
			$this->carryOnInNewJob( $e );
			return true;
		} catch ( Throwable $t ) {
			// We want to handle any potential errors gracefully.
			MWExceptionHandler::rollbackPrimaryChangesAndLog( $t );
			$this->jobError = $this->getLogMessage( $t );
			$this->notifyFailed();
			return true;
		} finally {
			$this->cleanup( $filePath );
		}

		$this->queueNotification( RequestStatus::Complete, '' );
		return true;
	}

	private function getTempDirectory(): string {
		$directory = (string)$this->config->get( ConfigNames::TempDirectory );
		if ( $directory === '' ) {
			return wfTempDir();
		}

		if ( !is_dir( $directory ) ) {
			wfMkdirParents( $directory, null, __METHOD__ );
		}

		return $directory;
	}

	private function getImportSource( string $filePath ): ?ImportStreamSource {
		$status = ImportStreamSource::newFromFile( $filePath );
		if ( !$status->isGood() ) {
			$this->jobError = "Import source for $filePath failed";
			$this->setLastError( $this->jobError );
			$this->notifyFailed();
			return null;
		}

		return $status->value;
	}

	private function importPages( ImportStreamSource $importStreamSource, string $filePath ): void {
		$user = User::newSystemUser( RequestManager::EXTENSION_USER, [ 'steal' => true ] );
		$importer = $this->wikiImporterFactory->getWikiImporter(
			$importStreamSource, new UltimateAuthority( $user )
		);

		$importer->disableStatisticsUpdate();
		$importer->setNoUpdates( true );
		$importer->setUsernamePrefix(
			$this->requestManager->getInterwikiPrefix(),
			(bool)$this->config->get( ConfigNames::AssignKnownUsers )
		);

		$total = PageCounter::count( $filePath );
		$done = 0;
		$lastUpdate = 0;

		$importer->setPageOutCallback( function () use ( $total, &$done, &$lastUpdate ): void {
			$this->beat( force: false );
			$done++;

			$now = time();
			if ( !$total || $now === $lastUpdate ) {
				return;
			}

			$lastUpdate = $now;
			$pages = min( $done, $total );
			$this->requestManager->setImportPercent( intdiv( $pages * 100, $total ), done: $pages, total: $total );
		} );

		$importer->doImport();
		if ( $total ) {
			$this->requestManager->setImportPercent( 100, done: $total, total: $total );
		}

		$this->beat( force: true );
	}

	private function importRemotePages(): void {
		$remote = $this->requestManager->getRemoteRequest();
		if ( $remote === null ) {
			throw new LogicException( 'The request has no wiki to import.' );
		}

		$lastUpdate = 0;
		$method = __METHOD__;
		$result = $this->remoteImporter->import(
			$this->requestID,
			$remote,
			$this->requestManager->getTarget(),
			$this->requestManager->getInterwikiPrefix(),
			function ( int $done, int $total ) use ( &$lastUpdate, $method ): void {
				$this->connectionProvider->commitAndWaitForReplication( $method, $this->ticket );
				$this->beat( force: false );

				$now = time();
				if ( $now === $lastUpdate && $done < $total ) {
					return;
				}

				$lastUpdate = $now;
				$this->releaseMemory();

				// A part of the import with no known total only has what is done so far.
				$this->requestManager->setImportPercent(
					$total > 0 ? intdiv( $done * 100, $total ) : null,
					$done,
					$total > 0 ? $total : null
				);
			},
			// Namespaces are only added once, in case the wiki does not take them up.
			!( $this->params['namespacesCreated'] ?? false ),
			fn (): bool => $this->isOutOfTime(),
			function ( RequestStage $stage ): void {
				$this->enterStage( $stage );
			},
			(int)( $this->params['filesDone'] ?? 0 ),
			// The pages are done when an import stopped during the files.
			$this->startStage->getPosition() >= RequestStage::Files->getPosition()
		);

		$this->storeReport( RemoteImportReport::format( $remote, $result ) );
		$this->beat( force: true );
	}

	/** The seconds that a job can run before it hands over to a new one, or 0 if it can run as long as it needs. */
	private function getTimeLimit(): int {
		$limit = (int)$this->config->get( ConfigNames::JobTimeLimit );
		if ( $limit !== 0 ) {
			return max( 0, $limit );
		}

		// Some of the time that PHP gives is left for the work that is in progress when the limit is reached.
		$maximum = (int)ini_get( 'max_execution_time' );
		return $maximum > 0 ? max( 10, intdiv( $maximum * 7, 10 ) ) : 0;
	}

	private function isOutOfTime(): bool {
		if ( $this->deadline > 0 && time() >= $this->deadline ) {
			$this->handoverReason = 'the time of the job was used';
			return true;
		}

		if ( $this->memoryLimit <= 0 || !$this->isMemoryHigh() ) {
			return false;
		}

		// What the caches hold is let go before the job gives up, as that may be all that is needed.
		$this->releaseMemory();
		if ( !$this->isMemoryHigh() ) {
			return false;
		}

		$this->handoverReason = sprintf(
			'the job used %s of the %s of memory that it may use',
			$this->formatMegabytes( memory_get_usage( true ) ),
			$this->formatMegabytes( $this->memoryLimit )
		);

		return true;
	}

	private function isMemoryHigh(): bool {
		return memory_get_usage( true ) * 100 >= $this->memoryLimit * self::MEMORY_HANDOVER_PERCENT;
	}

	/** Lets go of what the page and link caches hold, which grows with each page that is written. */
	private function releaseMemory(): void {
		$this->linkCache->clear();
		Title::clearCaches();
		gc_collect_cycles();
	}

	private function formatMegabytes( int $bytes ): string {
		return sprintf( '%.0f MB', $bytes / 1048576 );
	}

	/**
	 * Carries on the import in a new job, as this one used its time. Everything that was done is saved, and the
	 * new job starts from the time that was reached, so the job queue sees many short jobs and no long one.
	 */
	private function carryOnInNewJob( RemoteTimeLimitReached $reached ): void {
		$this->connectionProvider->commitAndWaitForReplication( __METHOD__, $this->ticket );

		$this->requestManager->appendImportOutput( 0, sprintf(
			"Carried on in a new job, as %s. The most memory used was %s.\n",
			$this->handoverReason,
			$this->formatMegabytes( memory_get_peak_usage( true ) )
		) );

		$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
			new JobSpecification(
				self::JOB_NAME,
				[
					'filesDone' => $reached->filesDone,
					'namespacesCreated' => (bool)( $this->params['namespacesCreated'] ?? false ),
					'requestid' => $this->requestID,
					'username' => $this->username,
				]
			)
		);

		$this->beat( force: true );
	}

	/**
	 * Starts the import again in a new job, which is how the wiki gets to know the namespaces that were added.
	 * What was imported so far is not lost, as an import can pick up where an earlier one stopped.
	 */
	private function startAgain( RemoteNamespacesCreated $created ): void {
		$text = 'Created the namespaces ' . implode( ', ', $created->ids ) . ".\n";
		$this->requestManager->appendImportOutput( 0, $text );

		$this->jobQueueGroupFactory->makeJobQueueGroup()->push(
			new JobSpecification(
				self::JOB_NAME,
				[
					'namespacesCreated' => true,
					'requestid' => $this->requestID,
					'username' => $this->username,
				]
			)
		);

		$this->beat( force: true );
	}

	/** Shows handlers what the import did, in the output of the request, and has the wiki of the requests keep it. */
	private function storeReport( string $report ): void {
		$this->requestManager->appendImportOutput( 0, $report );

		$this->jobQueueGroupFactory->makeJobQueueGroup( $this->getLoggingWiki() )->push(
			new JobSpecification(
				StoreImportOutputJob::JOB_NAME,
				[
					'part' => 0,
					'requestid' => $this->requestID,
					'text' => $report,
				]
			)
		);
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

	private function enterStage( RequestStage $stage ): bool {
		if ( $stage->getPosition() < $this->startStage->getPosition() ) {
			return false;
		}

		// Save the stage now. Otherwise this job keeps the request locked until it ends,
		// and the notify jobs cannot update the request while the import runs.
		$this->requestManager->setStage( $stage );
		$this->connectionProvider->commitAndWaitForReplication( __METHOD__, $this->ticket );

		return true;
	}

	private function cleanup( string $filePath ): void {
		$this->running = false;
		$this->heartbeat->clear( $this->requestID );

		if ( file_exists( $filePath ) ) {
			unlink( $filePath );
		}
	}

	private function beat( bool $force ): void {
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

	private function notifyFailed(): void {
		$status = $this->requestManager->hasImported() ? RequestStatus::Partial : RequestStatus::Failed;
		$this->queueNotification( $status, $this->jobError );
	}

	private function queueNotification( RequestStatus $status, string $error ): void {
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

	private function getLoggingWiki(): string {
		$dbr = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN );
		return $dbr->getDomainID();
	}

	public function allowRetries(): false {
		return false;
	}
}
