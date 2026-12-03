<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport;

use MediaWiki\Config\Config;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\AbuseFilter\AbuseFilterServices;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use MediaWiki\MediaWikiServices;
use Miraheze\RequestImport\Claim\CentralAuthClaimer;
use Miraheze\RequestImport\Claim\ClaimService;
use Miraheze\RequestImport\Claim\StubAccounts;
use Miraheze\RequestImport\Hooks\HookRunner;
use Miraheze\RequestImport\Notifications\AttentionNotifier;
use Miraheze\RequestImport\Progress\ImportHeartbeat;
use Miraheze\RequestImport\Progress\ImportOutput;
use Miraheze\RequestImport\Progress\ImportProgress;
use Miraheze\RequestImport\Progress\VerificationProgress;
use Miraheze\RequestImport\Remote\CredentialCipher;
use Miraheze\RequestImport\Remote\DnsHostResolver;
use Miraheze\RequestImport\Remote\HttpRemoteFetcher;
use Miraheze\RequestImport\Remote\PreflightChecker;
use Miraheze\RequestImport\Remote\RemoteAbuseFilterReader;
use Miraheze\RequestImport\Remote\RemoteAbuseFilterWriter;
use Miraheze\RequestImport\Remote\RemoteCredentialStore;
use Miraheze\RequestImport\Remote\RemoteDeletedFileImporter;
use Miraheze\RequestImport\Remote\RemoteExtrasChecker;
use Miraheze\RequestImport\Remote\RemoteExtrasImporter;
use Miraheze\RequestImport\Remote\RemoteFetcher;
use Miraheze\RequestImport\Remote\RemoteFileChecker;
use Miraheze\RequestImport\Remote\RemoteFileImporter;
use Miraheze\RequestImport\Remote\RemoteFileReader;
use Miraheze\RequestImport\Remote\RemoteFileVerifier;
use Miraheze\RequestImport\Remote\RemoteGroupGranter;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Remote\RemoteImportLogger;
use Miraheze\RequestImport\Remote\RemoteInterwikiReader;
use Miraheze\RequestImport\Remote\RemoteInterwikiWriter;
use Miraheze\RequestImport\Remote\RemoteLocalPages;
use Miraheze\RequestImport\Remote\RemoteLogReader;
use Miraheze\RequestImport\Remote\RemoteLogWriter;
use Miraheze\RequestImport\Remote\RemotePageReader;
use Miraheze\RequestImport\Remote\RemotePageRights;
use Miraheze\RequestImport\Remote\RemoteProtectionReader;
use Miraheze\RequestImport\Remote\RemoteProtectionWriter;
use Miraheze\RequestImport\Remote\RemoteReplayer;
use Miraheze\RequestImport\Remote\RemoteRequestStore;
use Miraheze\RequestImport\Remote\RemoteRequestSubmitter;
use Miraheze\RequestImport\Remote\RemoteRevisionChecker;
use Miraheze\RequestImport\Remote\RemoteRevisionReader;
use Miraheze\RequestImport\Remote\RemoteRevisionWriter;
use Miraheze\RequestImport\Remote\RemoteRightsChecker;
use Miraheze\RequestImport\Remote\RemoteSyncState;
use Miraheze\RequestImport\Remote\RemoteTargetPreparer;
use Miraheze\RequestImport\Remote\RemoteTitleMapper;
use Miraheze\RequestImport\Remote\RemoteUrlGuard;
use Miraheze\RequestImport\Remote\RemoteUserChecker;
use Miraheze\RequestImport\Remote\RemoteUserImporter;
use Miraheze\RequestImport\Remote\RemoteUserReader;
use Miraheze\RequestImport\Remote\RemoteUserResolver;
use Miraheze\RequestImport\Remote\RemoteVerifier;
use Miraheze\RequestImport\Remote\RemoteWikiCleaner;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Requirements\ExtensionNames;
use Miraheze\RequestImport\Requirements\RequirementChecker;
use Miraheze\RequestImport\Requirements\TargetStateProvider;
use Miraheze\RequestImport\Storage\RequestStorage;
use Miraheze\RequestImport\Upload\ArchiveReader;
use Miraheze\RequestImport\Upload\DumpProcessor;
use Miraheze\RequestImport\Upload\ExternalBinaries;
use Miraheze\RequestImport\Upload\ImageProcessor;
use Wikimedia\FileBackend\FSFile\TempFSFileFactory;
use function is_dir;
use function usleep;
use function wfMkdirParents;

// PHPUnit does not understand coverage for this file.
// It is covered though, see ServiceWiringTest.
// @codeCoverageIgnoreStart

return [
	'RequestImport.AttentionNotifier' => static function ( MediaWikiServices $services ): AttentionNotifier {
		return new AttentionNotifier( $services->getNotificationService() );
	},
	'RequestImport.ClaimService' => static function ( MediaWikiServices $services ): ClaimService {
		return new ClaimService(
			$services->getExtensionRegistry()->isLoaded( 'CentralAuth' ) ? new CentralAuthClaimer() : null,
			$services->getConnectionProvider(),
			$services->get( 'RequestImport.RemoteGroupGranter' ),
			$services->get( 'RequestImport.RemoteIdMap' ),
			LoggerFactory::getInstance( 'RequestImport' ),
			$services->get( 'RequestImport.RemoteWikiClient' ),
			new RemoteUserReader( $services->get( 'RequestImport.RemoteWikiClient' ) ),
			$services->getRenameUserFactory(),
			(string)$services->getMainConfig()->get( MainConfigNames::SecretKey ),
			$services->get( 'RequestImport.StubAccounts' ),
			$services->getUserFactory(),
			$services->getUserNameUtils(),
			$services->getWANObjectCache()
		);
	},
	'RequestImport.Config' => static function ( MediaWikiServices $services ): Config {
		return $services->getConfigFactory()->makeConfig( 'RequestImport' );
	},
	'RequestImport.CredentialCipher' => static function ( MediaWikiServices $services ): CredentialCipher {
		return new CredentialCipher(
			new ServiceOptions(
				CredentialCipher::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			)
		);
	},
	'RequestImport.DumpProcessor' => static function ( MediaWikiServices $services ): DumpProcessor {
		return new DumpProcessor(
			new ArchiveReader(
				$services->get( 'RequestImport.ExternalBinaries' ),
				$services->get( 'RequestImport.TempFSFileFactory' )
			),
			new ServiceOptions(
				DumpProcessor::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			),
			$services->get( 'RequestImport.TempFSFileFactory' ),
			$services->getUploadVerification()
		);
	},
	'RequestImport.ExtensionNames' => static function ( MediaWikiServices $services ): ExtensionNames {
		return new ExtensionNames(
			$services->getWANObjectCache(),
			new ServiceOptions(
				ExtensionNames::CONSTRUCTOR_OPTIONS,
				$services->getMainConfig()
			)
		);
	},
	'RequestImport.ExternalBinaries' => static function ( MediaWikiServices $services ): ExternalBinaries {
		return new ExternalBinaries(
			$services->getShellCommandFactory(),
			new ServiceOptions(
				ExternalBinaries::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			)
		);
	},
	'RequestImport.Heartbeat' => static function ( MediaWikiServices $services ): ImportHeartbeat {
		return new ImportHeartbeat( $services->getMainObjectStash() );
	},
	'RequestImport.HookRunner' => static function ( MediaWikiServices $services ): HookRunner {
		return new HookRunner( $services->getHookContainer() );
	},
	'RequestImport.ImageProcessor' => static function ( MediaWikiServices $services ): ImageProcessor {
		return new ImageProcessor(
			new ArchiveReader(
				$services->get( 'RequestImport.ExternalBinaries' ),
				$services->get( 'RequestImport.TempFSFileFactory' )
			),
			$services->getMimeAnalyzer(),
			new ServiceOptions(
				ImageProcessor::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' ),
				$services->getMainConfig()
			),
			$services->get( 'RequestImport.TempFSFileFactory' ),
			$services->getTitleFactory(),
			$services->getUploadVerification()
		);
	},
	'RequestImport.ImportOutput' => static function ( MediaWikiServices $services ): ImportOutput {
		return new ImportOutput( $services->getMainObjectStash() );
	},
	'RequestImport.ImportProgress' => static function ( MediaWikiServices $services ): ImportProgress {
		return new ImportProgress( $services->getMainObjectStash() );
	},
	'RequestImport.PreflightChecker' => static function ( MediaWikiServices $services ): PreflightChecker {
		$client = $services->get( 'RequestImport.RemoteWikiClient' );

		return new PreflightChecker(
			new RemoteRightsChecker(
				$client,
				$services->get( 'RequestImport.RemotePageRights' ),
				new RemoteTitleMapper( $services->getNamespaceInfo(), $services->getTitleFactory() )
			),
			$client,
			new ServiceOptions(
				PreflightChecker::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			),
			$services->get( 'RequestImport.TargetStateProvider' )
		);
	},
	'RequestImport.RemoteCredentialStore' => static function (
		MediaWikiServices $services
	): RemoteCredentialStore {
		return new RemoteCredentialStore(
			$services->getConnectionProvider(),
			$services->get( 'RequestImport.CredentialCipher' )
		);
	},
	'RequestImport.RemoteFetcher' => static function ( MediaWikiServices $services ): RemoteFetcher {
		return new HttpRemoteFetcher(
			$services->getHttpRequestFactory(),
			new RemoteUrlGuard(
				new DnsHostResolver(),
				(string)$services->getMainConfig()->get( MainConfigNames::HTTPProxy ) !== ''
			),
			new ServiceOptions(
				HttpRemoteFetcher::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			),
			false
		);
	},
	'RequestImport.RemoteGroupGranter' => static function ( MediaWikiServices $services ): RemoteGroupGranter {
		return new RemoteGroupGranter(
			$services->getMainConfig(),
			$services->getGroupPermissionsLookup(),
			$services->get( 'RequestImport.HookRunner' ),
			new ServiceOptions(
				RemoteGroupGranter::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			),
			$services->getUserGroupManager()
		);
	},
	'RequestImport.RemoteIdMap' => static function ( MediaWikiServices $services ): RemoteIdMap {
		return new RemoteIdMap( $services->getConnectionProvider() );
	},
	'RequestImport.RemoteImporter' => static function ( MediaWikiServices $services ): RemoteImporter {
		$client = $services->get( 'RequestImport.RemoteWikiClient' );
		$connectionProvider = $services->getConnectionProvider();
		$fileReader = new RemoteFileReader( $client );
		$fileVerifier = new RemoteFileVerifier(
			$services->getMimeAnalyzer(),
			new ServiceOptions(
				RemoteFileVerifier::CONSTRUCTOR_OPTIONS,
				$services->getMainConfig()
			),
			$services->getUploadVerification()
		);
		$idMap = $services->get( 'RequestImport.RemoteIdMap' );
		$syncState = new RemoteSyncState( $connectionProvider );
		$pageRights = $services->get( 'RequestImport.RemotePageRights' );
		$titleMapper = new RemoteTitleMapper( $services->getNamespaceInfo(), $services->getTitleFactory() );
		$userResolver = new RemoteUserResolver( $services->getUserFactory() );
		$groupGranter = $services->get( 'RequestImport.RemoteGroupGranter' );
		$userReader = new RemoteUserReader( $client );
		$stubAccounts = $services->get( 'RequestImport.StubAccounts' );
		$userImporter = new RemoteUserImporter(
			$services->getActorStore(),
			$services->getDatabaseBlockStore(),
			$connectionProvider,
			$groupGranter,
			$idMap,
			$userReader,
			$stubAccounts,
			$titleMapper,
			$services->getUserFactory(),
			$userResolver
		);

		$protectionWriter = new RemoteProtectionWriter(
			$services->getCommentStore(),
			$connectionProvider,
			$services->getRestrictionStore(),
			new ServiceOptions(
				RemoteProtectionWriter::CONSTRUCTOR_OPTIONS,
				$services->getMainConfig()
			)
		);

		$abuseFilterReader = new RemoteAbuseFilterReader( $client );
		$interwikiReader = new RemoteInterwikiReader( $client );
		$interwikiWriter = new RemoteInterwikiWriter( $connectionProvider, $services->getInterwikiLookup() );
		$logReader = new RemoteLogReader( $client );
		$protectionReader = new RemoteProtectionReader( $client );
		$revisionReader = new RemoteRevisionReader( $client );
		$revisionWriter = new RemoteRevisionWriter(
			$services->getChangeTagsStore(),
			$connectionProvider,
			$services->getContentHandlerFactory(),
			$pageRights,
			$userResolver,
			$services->getRevisionStore(),
			new ServiceOptions(
				RemoteRevisionWriter::CONSTRUCTOR_OPTIONS,
				$services->getMainConfig()
			),
			$services->getSlotRoleRegistry(),
			$services->getWikiPageFactory()
		);

		// Filters can only be added to a wiki that has the extension for them.
		$hasAbuseFilter = $services->getExtensionRegistry()->isLoaded( 'Abuse Filter' );
		$abuseFilterWriter = $hasAbuseFilter ?
			new RemoteAbuseFilterWriter(
				$services->getActorNormalization(),
				$connectionProvider,
				AbuseFilterServices::getFilterStore( $services )
			) :
			null;

		return new RemoteImporter(
			static function ( int $milliseconds ): void {
				usleep( $milliseconds * 1000 );
			},
			$services->get( 'RequestImport.RemoteCredentialStore' ),
			new RemoteDeletedFileImporter(
				$services->getActorNormalization(),
				$services->getCommentStore(),
				$connectionProvider,
				$fileReader,
				$fileVerifier,
				$userResolver,
				$services->getRepoGroup(),
				new ServiceOptions(
					RemoteDeletedFileImporter::CONSTRUCTOR_OPTIONS,
					$services->get( 'RequestImport.Config' )
				),
				$services->get( 'RequestImport.TempFSFileFactory' )
			),
			new RemoteExtrasImporter(
				$abuseFilterReader,
				$abuseFilterWriter,
				$idMap,
				$interwikiReader,
				$interwikiWriter,
				$protectionReader,
				$protectionWriter,
				$titleMapper
			),
			new RemoteFileImporter(
				$connectionProvider,
				$services->getMimeAnalyzer(),
				$fileReader,
				$fileVerifier,
				$userResolver,
				$services->getRepoGroup(),
				new ServiceOptions(
					RemoteFileImporter::CONSTRUCTOR_OPTIONS,
					$services->get( 'RequestImport.Config' )
				),
				$services->get( 'RequestImport.TempFSFileFactory' ),
				$services->getTitleFactory()
			),
			$idMap,
			new RemoteImportLogger(),
			$logReader,
			new RemoteLogWriter( $connectionProvider, $userResolver ),
			new RemoteReplayer(
				$idMap,
				new RemoteLocalPages( $connectionProvider, $services->getLinkCache() ),
				$logReader,
				new RemotePageReader( $client ),
				$protectionWriter,
				$revisionReader,
				$revisionWriter,
				$titleMapper
			),
			$revisionReader,
			$revisionWriter,
			$syncState,
			new RemoteTargetPreparer(
				$services->getConnectionProvider(),
				$services->get( 'RequestImport.HookRunner' ),
				$services->getNamespaceInfo()
			),
			$titleMapper,
			$userImporter,
			new RemoteVerifier(
				$connectionProvider,
				new RemoteExtrasChecker(
					$connectionProvider,
					$abuseFilterReader,
					$idMap,
					$interwikiReader,
					$interwikiWriter,
					$logReader,
					$protectionReader,
					$revisionReader,
					$syncState,
					$titleMapper,
					$hasAbuseFilter
				),
				new RemoteFileChecker( $connectionProvider, $fileReader, $syncState ),
				$idMap,
				new RemoteRevisionChecker(
					$connectionProvider,
					$idMap,
					$revisionReader,
					$revisionWriter,
					$syncState,
					$titleMapper,
					$services->getSlotRoleStore()
				),
				new RemoteUserChecker(
					$idMap,
					$userImporter,
					$userReader,
					$stubAccounts,
					$services->getUserFactory()
				),
				$client
			),
			$services->get( 'RequestImport.RemoteWikiCleaner' ),
			$client,
			new ServiceOptions(
				RemoteImporter::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			)
		);
	},
	'RequestImport.RemotePageRights' => static function ( MediaWikiServices $services ): RemotePageRights {
		return new RemotePageRights(
			new ServiceOptions( RemotePageRights::CONSTRUCTOR_OPTIONS, $services->getMainConfig() )
		);
	},
	'RequestImport.RemoteRequestStore' => static function ( MediaWikiServices $services ): RemoteRequestStore {
		return new RemoteRequestStore( $services->getConnectionProvider() );
	},
	'RequestImport.RemoteRequestSubmitter' => static function (
		MediaWikiServices $services
	): RemoteRequestSubmitter {
		return new RemoteRequestSubmitter(
			$services->getConnectionProvider(),
			$services->get( 'RequestImport.PreflightChecker' ),
			$services->get( 'RequestImport.RemoteCredentialStore' ),
			$services->get( 'RequestImport.RemoteRequestStore' ),
			new RemoteTargetPreparer(
				$services->getConnectionProvider(),
				$services->get( 'RequestImport.HookRunner' ),
				$services->getNamespaceInfo()
			),
			new ServiceOptions(
				RemoteRequestSubmitter::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			)
		);
	},
	'RequestImport.RemoteWikiCleaner' => static function ( MediaWikiServices $services ): RemoteWikiCleaner {
		return new RemoteWikiCleaner(
			$services->getConnectionProvider(),
			$services->get( 'RequestImport.RemoteIdMap' ),
			$services->getRepoGroup(),
			new RemoteSyncState( $services->getConnectionProvider() )
		);
	},
	'RequestImport.RemoteWikiClient' => static function ( MediaWikiServices $services ): RemoteWikiClient {
		return new RemoteWikiClient( $services->get( 'RequestImport.RemoteFetcher' ) );
	},
	'RequestImport.RequestManager' => static function ( MediaWikiServices $services ): RequestManager {
		return new RequestManager(
			$services->getConnectionProvider(),
			$services->get( 'RequestImport.HookRunner' ),
			$services->getInterwikiLookup(),
			$services->getJobQueueGroupFactory(),
			$services->getNotificationService(),
			$services->get( 'RequestImport.RemoteCredentialStore' ),
			$services->get( 'RequestImport.RemoteRequestStore' ),
			$services->get( 'RequestImport.Storage' ),
			RequestContext::getMain(),
			new ServiceOptions(
				RequestManager::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			),
			$services->getUserFactory(),
			$services->get( 'RequestImport.ImportOutput' ),
			$services->get( 'RequestImport.ImportProgress' ),
			$services->get( 'RequestImport.RequirementChecker' ),
			$services->get( 'RequestImport.TargetStateProvider' ),
			$services->get( 'RequestImport.VerificationProgress' ),
			$services->has( 'ManageWikiModuleFactory' ) ?
				$services->get( 'ManageWikiModuleFactory' ) : null
		);
	},
	'RequestImport.RequirementChecker' => static function ( MediaWikiServices $services ): RequirementChecker {
		return new RequirementChecker( new ServiceOptions(
			RequirementChecker::CONSTRUCTOR_OPTIONS,
			$services->get( 'RequestImport.Config' )
		) );
	},
	'RequestImport.Storage' => static function ( MediaWikiServices $services ): RequestStorage {
		return new RequestStorage(
			$services->getFileBackendGroup(),
			new ServiceOptions(
				RequestStorage::CONSTRUCTOR_OPTIONS,
				$services->get( 'RequestImport.Config' )
			)
		);
	},
	'RequestImport.StubAccounts' => static function ( MediaWikiServices $services ): StubAccounts {
		return new StubAccounts(
			$services->getExtensionRegistry()->isLoaded( 'CentralAuth' ) ? new CentralAuthClaimer() : null,
			$services->getConnectionProvider(),
			$services->getUserNameUtils()
		);
	},
	'RequestImport.TargetStateProvider' => static function ( MediaWikiServices $services ): TargetStateProvider {
		return new TargetStateProvider(
			$services->getActorStoreFactory(),
			$services->get( 'RequestImport.HookRunner' ),
			$services->getUserGroupManagerFactory()
		);
	},
	'RequestImport.TempFSFileFactory' => static function ( MediaWikiServices $services ): TempFSFileFactory {
		$config = $services->get( 'RequestImport.Config' );
		'@phan-var Config $config';
		$directory = $config->get( ConfigNames::TempDirectory );
		if ( $directory === null || $directory === '' ) {
			return $services->getTempFSFileFactory();
		}

		// A directory that cannot be made is left for the first file that is written there to complain about.
		if ( !is_dir( $directory ) ) {
			wfMkdirParents( $directory, null, 'RequestImport.TempFSFileFactory' );
		}

		return new TempFSFileFactory( $directory );
	},
	'RequestImport.VerificationProgress' => static function ( MediaWikiServices $services ): VerificationProgress {
		return new VerificationProgress( $services->getMainObjectStash() );
	},
];

// @codeCoverageIgnoreEnd
