<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Jobs;

use LogicException;
use MediaWiki\Config\Config;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Page\LinkCache;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Progress\ImportHeartbeat;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Remote\RemoteImportReport;
use Miraheze\RequestImport\Remote\RemoteNamespacesCreated;
use Miraheze\RequestImport\Remote\RemoteTimeLimitReached;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStage;
use Miraheze\RequestImport\Request\RequestStatus;
use Throwable;
use Wikimedia\Rdbms\IConnectionProvider;
use function gc_collect_cycles;
use function implode;
use function ini_get;
use function intdiv;
use function max;
use function memory_get_peak_usage;
use function memory_get_usage;
use function sprintf;
use function time;
use function wfShorthandToInteger;

/**
 * Imports the pages of a wiki from its address. The wiki is read in batches, and a job that has used its time or
 * its memory hands over to a new one, which carries on from what was saved.
 */
class ImportRemoteJob extends ImportJob {

	public const string JOB_NAME = 'ImportRemoteJob';

	private const int MEMORY_HANDOVER_PERCENT = 70;

	/** The time that the job stops at, or 0 for no limit. A job that is out of time carries on in a new one. */
	private int $deadline = 0;

	private int $memoryLimit = 0;

	private string $handoverReason = 'the time of the job was used';

	/** @param array<string, mixed> $params */
	public function __construct(
		array $params,
		IConnectionProvider $connectionProvider,
		Config $config,
		ImportHeartbeat $heartbeat,
		private readonly RemoteImporter $remoteImporter,
		RequestManager $requestManager,
		JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly LinkCache $linkCache,
		private readonly UserFactory $userFactory,
	) {
		parent::__construct(
			self::JOB_NAME,
			$params,
			$connectionProvider,
			$config,
			$heartbeat,
			$requestManager,
			$jobQueueGroupFactory
		);
	}

	/** @inheritDoc */
	protected function import(): true {
		$limit = $this->getTimeLimit();
		$this->deadline = $limit > 0 ? time() + $limit : 0;
		$this->memoryLimit = wfShorthandToInteger( (string)ini_get( 'memory_limit' ), 0 );

		$this->queueNotification( RequestStatus::InProgress, '' );

		if ( !$this->startStage->hasImported() ) {
			$this->enterStage( RequestStage::Namespaces );
			$this->enterStage( RequestStage::Import );
			$this->importRemotePages();
		}

		return true;
	}

	/** @inheritDoc */
	protected function handleInterruption( Throwable $t ): bool {
		if ( $t instanceof RemoteNamespacesCreated ) {
			$this->startAgain( $t );
			return true;
		}

		if ( $t instanceof RemoteTimeLimitReached ) {
			$this->carryOnInNewJob( $t );
			return true;
		}

		return false;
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
			$this->startStage->getPosition() >= RequestStage::Files->getPosition(),
			$this->getRequesterOnTarget()
		);

		$this->storeReport( RemoteImportReport::format( $remote, $result ) );
		$this->beat( force: true );
	}

	/** The requester with the rights that they have on this wiki, or without any if they have no account here. */
	private function getRequesterOnTarget(): User {
		$name = $this->requestManager->getRequesterName();
		$user = $name === null ? null : $this->userFactory->newFromName( $name );

		return $user !== null && $user->isRegistered() ? $user : $this->userFactory->newAnonymous();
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
}
