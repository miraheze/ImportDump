<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Jobs;

use MediaWiki\Config\Config;
use MediaWiki\Import\ImportStreamSource;
use MediaWiki\Import\WikiImporterFactory;
use MediaWiki\JobQueue\JobQueueGroupFactory;
use MediaWiki\Permissions\UltimateAuthority;
use MediaWiki\User\User;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Hooks\HookRunner;
use Miraheze\RequestImport\Progress\ImportHeartbeat;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStage;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Upload\PageCounter;
use Wikimedia\Rdbms\IConnectionProvider;
use function file_exists;
use function intdiv;
use function is_dir;
use function min;
use function time;
use function unlink;
use function wfMkdirParents;
use function wfTempDir;

/** Imports the pages of an XML file that was uploaded for a request. */
class ImportXmlJob extends ImportJob {

	public const string JOB_NAME = 'ImportXmlJob';

	private string $filePath = '';

	/** @param array<string, mixed> $params */
	public function __construct(
		array $params,
		IConnectionProvider $connectionProvider,
		Config $config,
		ImportHeartbeat $heartbeat,
		private readonly HookRunner $hookRunner,
		RequestManager $requestManager,
		JobQueueGroupFactory $jobQueueGroupFactory,
		private readonly WikiImporterFactory $wikiImporterFactory,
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
	protected function import(): bool {
		$this->filePath = $this->getTempDirectory() . '/' . $this->requestManager->getFileName();

		$importStreamSource = null;
		if ( !$this->startStage->hasImported() ) {
			$this->enterStage( RequestStage::Download );

			$this->hookRunner->onRequestImportXmlGetFile( $this->filePath, $this->requestManager );

			// @phan-suppress-next-line SecurityCheck-PathTraversal False positive
			$importStreamSource = $this->getImportSource( $this->filePath );
			if ( !$importStreamSource ) {
				return false;
			}
		}

		$this->queueNotification( RequestStatus::InProgress, '' );

		if ( $importStreamSource ) {
			$this->enterStage( RequestStage::Import );
			// @phan-suppress-next-line SecurityCheck-PathTraversal False positive
			$this->importPages( $importStreamSource, $this->filePath );
		}

		return true;
	}

	/** @inheritDoc */
	protected function cleanup(): void {
		parent::cleanup();

		if ( $this->filePath !== '' && file_exists( $this->filePath ) ) {
			unlink( $this->filePath );
		}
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
			true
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
}
