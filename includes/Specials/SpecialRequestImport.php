<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Specials;

use MediaWiki\Api\ApiUpload;
use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Exception\PermissionsError;
use MediaWiki\Exception\UserBlockedError;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\Html\Html;
use MediaWiki\JobQueue\JobQueueGroup;
use MediaWiki\JobQueue\JobSpecification;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWiki\Notification\NotificationService;
use MediaWiki\Notification\RecipientSet;
use MediaWiki\SpecialPage\FormSpecialPage;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use MediaWiki\Upload\Exception\UploadStashException;
use MediaWiki\Upload\UploadBase;
use MediaWiki\Upload\UploadFromFile;
use MediaWiki\Upload\UploadFromStash;
use MediaWiki\Upload\UploadFromUrl;
use MediaWiki\Upload\UploadStash;
use MediaWiki\Upload\UploadStashFile;
use MediaWiki\Upload\UploadVerification;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentity;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\ManageWiki\Helpers\Factories\ModuleFactory;
use Miraheze\RequestImport\Api\ApiRequestImportUpload;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Jobs\ProcessUploadJob;
use Miraheze\RequestImport\Notifications\AttentionNotifier;
use Miraheze\RequestImport\Notifications\RequestNotification;
use Miraheze\RequestImport\Remote\RemoteCredentials;
use Miraheze\RequestImport\Remote\RemoteCredentialStore;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteRequestSubmitter;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use Miraheze\RequestImport\Storage\RequestStorage;
use Miraheze\RequestImport\Upload\ArchiveReader;
use Miraheze\RequestImport\Upload\DumpProcessor;
use Miraheze\RequestImport\Upload\DumpResult;
use Miraheze\RequestImport\Upload\RequestImportUploadFromChunks;
use Miraheze\RequestImport\Upload\UploadedParts;
use Wikimedia\Mime\MimeAnalyzer;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\Platform\ISQLPlatform;
use function array_filter;
use function array_map;
use function array_push;
use function array_values;
use function ctype_space;
use function get_class;
use function in_array;
use function max;
use function min;
use function trim;
use const PHP_INT_MAX;
use const UPLOAD_ERR_NO_FILE;

class SpecialRequestImport extends FormSpecialPage {

	/** The extra content of a wiki that is ticked from the start, as most requests want all of it. */
	private const array DEFAULT_REMOTE_OPTIONS = [ 'deleted', 'logs', 'protections' ];

	/** What the archive formats are called in the help text. */
	private const array FORMAT_NAMES = [
		ArchiveReader::FORMAT_ZIP => 'ZIP',
		ArchiveReader::FORMAT_TAR => 'TAR',
		ArchiveReader::FORMAT_GZIP => 'GZIP',
		ArchiveReader::FORMAT_BZIP2 => 'BZIP2',
		ArchiveReader::FORMAT_XZ => 'XZ',
		ArchiveReader::FORMAT_SEVEN_ZIP => '7z',
	];

	/** The extensions that a TAR has when it is compressed with a format. */
	private const array COMPRESSED_TAR_EXTENSIONS = [
		ArchiveReader::FORMAT_GZIP => [ '.tar.gz', '.tgz' ],
		ArchiveReader::FORMAT_BZIP2 => [ '.tar.bz2' ],
		ArchiveReader::FORMAT_XZ => [ '.tar.xz', '.txz' ],
	];

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly AttentionNotifier $attentionNotifier,
		private readonly DumpProcessor $dumpProcessor,
		private readonly RequestManager $requestManager,
		private readonly RequestStorage $storage,
		private readonly JobQueueGroup $jobQueueGroup,
		private readonly MimeAnalyzer $mimeAnalyzer,
		private readonly NotificationService $notificationService,
		private readonly RemoteRequestSubmitter $remoteSubmitter,
		private readonly RepoGroup $repoGroup,
		private readonly UploadVerification $uploadVerification,
		private readonly UserFactory $userFactory,
		private readonly ?ModuleFactory $moduleFactory,
	) {
		parent::__construct( 'RequestImport' );
	}

	/**
	 * @param ?string $par
	 * @throws ErrorPageError
	 */
	public function execute( $par ): void {
		$this->requireLogin( 'requestimport-notloggedin' );
		$this->setParameter( $par );
		$this->setHeaders();

		$dbr = $this->connectionProvider->getReplicaDatabase( RequestManager::VIRTUAL_DOMAIN );
		if ( !WikiMap::isCurrentWikiDbDomain( $dbr->getDomainID() ) ) {
			throw new ErrorPageError( 'requestimport-notcentral', 'requestimport-notcentral-text' );
		}

		$this->checkPermissions();

		if ( $this->getConfig()->get( ConfigNames::HelpUrl ) ) {
			$this->getOutput()->addHelpLink( $this->getConfig()->get( ConfigNames::HelpUrl ), true );
		}

		if ( $this->useChunkedUploads() ) {
			$this->addChunkedUploadModule();
		}

		if (
			$this->getConfig()->get( ConfigNames::EnableRemoteImports ) ||
			$this->getConfig()->get( ConfigNames::EnableImageImports )
		) {
			$this->getOutput()->addModules( [ 'ext.requestimport.preflight' ] );
			$this->getOutput()->addModuleStyles( [ 'ext.requestimport.oouiform.styles' ] );
		}

		$form = $this->getForm();
		if ( $form->show() ) {
			$this->onSuccess();
		}
	}

	/** @inheritDoc */
	protected function getFormFields(): array {
		$remoteEnabled = (bool)$this->getConfig()->get( ConfigNames::EnableRemoteImports );
		$imagesEnabled = (bool)$this->getConfig()->get( ConfigNames::EnableImageImports );

		// An update of an earlier import links here with the wiki already filled in.
		$request = $this->getRequest();
		$prefilled = $remoteEnabled && $request->getVal( 'remote' ) === '1';

		$formDescriptor = [];
		if ( $remoteEnabled || $imagesEnabled ) {
			$formDescriptor['ImportModes'] = [
				'type' => 'info',
				'default' => Html::element( 'div', [
					'id' => 'ext-requestimport-modes',
					'data-images' => $imagesEnabled ? '1' : '0',
					'data-remote' => $remoteEnabled ? '1' : '0',
				] ),
				'raw' => true,
			];
		}

		$formDescriptor['source'] = [
			'type' => 'url',
			'label-message' => 'requestimport-label-source',
			'help-message' => 'requestimport-help-source',
			'default' => $prefilled ? $request->getVal( 'source', '' ) : '',
			'required' => true,
		];

		if ( $remoteEnabled ) {
			$formDescriptor['RemotePreflight'] = [
				'type' => 'info',
				'default' => Html::element( 'div', [ 'id' => 'ext-requestimport-preflight' ] ),
				'raw' => true,
				'hide-if' => [ '!==', 'wpRemoteImport', '1' ],
			];
		}

		$formDescriptor['target'] = [
			'type' => 'text',
			'label-message' => 'requestimport-label-target',
			'help-message' => 'requestimport-help-target',
			'default' => $prefilled ? $request->getVal( 'target', '' ) : '',
			'required' => true,
			'validation-callback' => [ $this, 'isValidDatabase' ],
		];

		if ( $remoteEnabled ) {
			$formDescriptor += $this->getRemoteFields( $prefilled );
		}

		// With images that can also be uploaded, say that this field is for the XML.
		// Messages that can be used here:
		// * requestimport-label-upload-file
		// * requestimport-label-upload-xml
		$fileLabel = $this->getConfig()->get( ConfigNames::EnableImageImports ) ?
			'requestimport-label-upload-xml' :
			'requestimport-label-upload-file';

		if ( $this->getConfig()->get( ConfigNames::EnableImageImports ) ) {
			$formDescriptor['UploadEither'] = [
				'type' => 'info',
				'default' => $this->msg( 'requestimport-help-upload-either' )->text(),
				'cssclass' => 'ext-requestimport-pane-upload',
			];
		}

		if (
			UploadFromUrl::isEnabled() &&
			UploadFromUrl::isAllowed( $this->getUser() ) === true
		) {
			$formDescriptor += [
				'UploadSourceType' => [
					'type' => 'radio',
					'label-message' => 'requestimport-label-upload-source-type',
					'default' => 'File',
					'cssclass' => 'ext-requestimport-pane-xml',
					'options-messages' => [
						'requestimport-label-upload-source-file' => 'File',
						'requestimport-label-upload-source-url' => 'Url',
					],
				],
				'UploadFile' => [
					'type' => 'file',
					'label-message' => $fileLabel,
					'help-messages' => $this->getUploadHelp(),
					'hide-if' => [ '!==', 'wpUploadSourceType', 'File' ],
					'cssclass' => 'ext-requestimport-pane-xml',
					'accept' => $this->dumpProcessor->getAcceptedClientMimeTypes(),
				],
				'UploadFileURL' => [
					'type' => 'url',
					'label-message' => 'requestimport-label-upload-xml-url',
					'help-message' => 'requestimport-help-upload-xml-url',
					'hide-if' => [ '!==', 'wpUploadSourceType', 'Url' ],
					'cssclass' => 'ext-requestimport-pane-xml',
				],
			];
		} else {
			$formDescriptor += [
				'UploadFile' => [
					'type' => 'file',
					'label-message' => $fileLabel,
					'help-messages' => $this->getUploadHelp(),
					'cssclass' => 'ext-requestimport-pane-xml',
					'accept' => $this->dumpProcessor->getAcceptedClientMimeTypes(),
				],
			];
		}

		if ( $this->getConfig()->get( ConfigNames::EnableImageImports ) ) {
			$formDescriptor['UploadImages'] = [
				'type' => 'file',
				'label-message' => 'requestimport-label-upload-images',
				'help-message' => 'requestimport-help-upload-images',
				'cssclass' => 'ext-requestimport-pane-images',
				'accept' => $this->dumpProcessor->getArchiveClientMimeTypes(),
			];

			$formDescriptor['SkipDupes'] = [
				'type' => 'check',
				'label-message' => 'requestimport-label-skip-dupes',
				'help-message' => 'requestimport-help-skip-dupes',
				'cssclass' => 'ext-requestimport-pane-images',
				'default' => false,
			];
		}

		if ( $this->useChunkedUploads() ) {
			$formDescriptor['UploadFileKey'] = [
				'type' => 'hidden',
				'default' => '',
			];

			if ( $this->getConfig()->get( ConfigNames::EnableImageImports ) ) {
				$formDescriptor['UploadImagesFileKey'] = [
					'type' => 'hidden',
					'default' => '',
				];
			}
		}

		$formDescriptor += [
			'reason' => [
				'type' => 'textarea',
				'rows' => 6,
				'label-message' => 'requestimport-label-reason',
				'help-message' => 'requestimport-help-reason',
				'required' => true,
				'validation-callback' => [ $this, 'isValidReason' ],
			],
		];

		return $formDescriptor;
	}

	/** @return array<string, array<string, mixed>> The fields for importing a wiki from its address. */
	private function getRemoteFields( bool $prefilled ): array {
		$hideUnlessRemote = [ '!==', 'wpRemoteImport', '1' ];
		$fields = [
			// The tabs at the top of the form set this, so it is only shown without scripts.
			'RemoteImport' => [
				'type' => 'check',
				'label-message' => 'requestimport-label-remote',
				'help-message' => 'requestimport-help-remote',
				'cssclass' => 'ext-requestimport-remote-toggle',
				'default' => $prefilled,
			],
			'RemoteOptionsTitle' => $this->getGroupTitle( 'requestimport-label-remote-options-title' ),
		];

		// Pages and files are always imported, so these only say so.
		foreach ( [ 'pages', 'files' ] as $always ) {
			// Messages that can be used here:
			// * requestimport-label-remote-always-files
			// * requestimport-label-remote-always-pages
			$fields["RemoteAlways-$always"] = [
				'type' => 'check',
				'label-message' => "requestimport-label-remote-always-$always",
				'default' => true,
				'disabled' => true,
				'cssclass' => 'ext-requestimport-option',
				'hide-if' => $hideUnlessRemote,
			];
		}

		$allowed = $this->getConfig()->get( ConfigNames::RemoteOptions );
		foreach ( RemoteImportOptions::NAMES as $name ) {
			if ( !( $allowed[$name] ?? false ) ) {
				continue;
			}

			// Emptying the wiki is only offered to those who may do it.
			if ( $name === 'clearwiki' && !$this->getAuthority()->isAllowed( 'requestimport-clearwiki' ) ) {
				continue;
			}

			// Messages that can be used here:
			// * requestimport-help-remote-option-abusefilters
			// * requestimport-help-remote-option-blocks
			// * requestimport-help-remote-option-clearwiki
			// * requestimport-help-remote-option-deleted
			// * requestimport-help-remote-option-interlanguage
			// * requestimport-help-remote-option-interwiki
			// * requestimport-help-remote-option-logs
			// * requestimport-help-remote-option-preserveids
			// * requestimport-help-remote-option-protections
			// * requestimport-help-remote-option-skipcomments
			// * requestimport-help-remote-option-stubusers
			// * requestimport-label-remote-option-abusefilters
			// * requestimport-label-remote-option-blocks
			// * requestimport-label-remote-option-clearwiki
			// * requestimport-label-remote-option-deleted
			// * requestimport-label-remote-option-interlanguage
			// * requestimport-label-remote-option-interwiki
			// * requestimport-label-remote-option-logs
			// * requestimport-label-remote-option-preserveids
			// * requestimport-label-remote-option-protections
			// * requestimport-label-remote-option-skipcomments
			// * requestimport-label-remote-option-stubusers
			$field = [
				'type' => 'check',
				'help-message' => "requestimport-help-remote-option-$name",
				'default' => in_array( $name, self::DEFAULT_REMOTE_OPTIONS, true ),
				'cssclass' => 'ext-requestimport-option',
				'hide-if' => $hideUnlessRemote,
			];

			if ( $name === 'deleted' ) {
				$field['label-raw'] = $this->msg( 'requestimport-label-remote-option-deleted' )->escaped() . ' ' .
					Html::element(
						'span',
						[ 'class' => 'ext-requestimport-hint' ],
						$this->msg( 'requestimport-remote-needs-login' )->text()
					);
			} else {
				$field['label-message'] = "requestimport-label-remote-option-$name";
			}

			$fields["RemoteOption-$name"] = $field;

			if ( $name === 'clearwiki' ) {
				// Everything that is on the wiki is removed, so the name of the wiki has to be typed.
				$fields['RemoteClearConfirm'] = [
					'type' => 'text',
					'label-message' => 'requestimport-label-remote-clear-confirm',
					'help-message' => 'requestimport-help-remote-clear-confirm',
					'default' => '',
					'maxlength' => 255,
					'cssclass' => 'ext-requestimport-option',
					'hide-if' => [ 'OR', $hideUnlessRemote, [ '!==', 'wpRemoteOption-clearwiki', '1' ] ],
				];
			}
		}

		foreach ( RemoteImportOptions::LIST_NAMES as $name ) {
			if ( !( $allowed[$name] ?? false ) ) {
				continue;
			}

			// Messages that can be used here:
			// * requestimport-help-remote-option-logtypes
			// * requestimport-help-remote-option-namespaces
			// * requestimport-help-remote-option-pageids
			// * requestimport-label-remote-option-logtypes
			// * requestimport-label-remote-option-namespaces
			// * requestimport-label-remote-option-pageids
			$fields["RemoteOption-$name"] = [
				'type' => $name === 'pageids' ? 'textarea' : 'text',
				'label-message' => "requestimport-label-remote-option-$name",
				'help-message' => "requestimport-help-remote-option-$name",
				'default' => '',
				'maxlength' => $name === 'pageids' ? 50000 : 255,
				'cssclass' => 'ext-requestimport-option',
				'hide-if' => $hideUnlessRemote,
			] + ( $name === 'pageids' ? [ 'rows' => 4 ] : [] );
		}

		foreach ( RemoteImportOptions::ADDRESS_NAMES as $name ) {
			if ( !( $allowed[$name] ?? false ) ) {
				continue;
			}

			// Messages that can be used here:
			// * requestimport-help-remote-option-imagesurl
			// * requestimport-label-remote-option-imagesurl
			$fields["RemoteOption-$name"] = [
				'type' => 'url',
				'label-message' => "requestimport-label-remote-option-$name",
				'help-message' => "requestimport-help-remote-option-$name",
				'default' => '',
				'maxlength' => RemoteImportOptions::MAX_ADDRESS_LENGTH,
				'cssclass' => 'ext-requestimport-option',
				'hide-if' => $hideUnlessRemote,
			];
		}

		$fields['RemoteLoginTitle'] = $this->getGroupTitle( 'requestimport-label-remote-login-title' );

		$fields['RemoteUsername'] = [
			'type' => 'text',
			'label-message' => 'requestimport-label-remote-username',
			'help-message' => 'requestimport-help-remote-login',
			'default' => '',
			'maxlength' => RemoteCredentialStore::MAX_LENGTH,
			'autocomplete' => 'off',
			'hide-if' => $hideUnlessRemote,
		];

		$fields['RemotePassword'] = [
			'type' => 'password',
			'label-message' => 'requestimport-label-remote-password',
			'default' => '',
			'maxlength' => RemoteCredentialStore::MAX_LENGTH,
			'autocomplete' => 'off',
			'hide-if' => $hideUnlessRemote,
		];

		return $fields;
	}

	/** @return array<string, mixed> A heading over a group of the fields that import a wiki from its address. */
	private function getGroupTitle( string $message ): array {
		return [
			'type' => 'info',
			'default' => Html::element(
				'div',
				[ 'class' => 'ext-requestimport-group-title' ],
				$this->msg( $message )->text()
			),
			'raw' => true,
			'hide-if' => [ '!==', 'wpRemoteImport', '1' ],
		];
	}

	/**
	 * @inheritDoc
	 * @throws PermissionsError
	 */
	public function onSubmit( array $data ): Status {
		$token = $this->getRequest()->getVal( 'wpEditToken' );
		$userToken = $this->getContext()->getCsrfTokenSet();
		if ( !$userToken->matchToken( $token ) ) {
			return Status::newFatal( 'sessionfailure' );
		}

		if (
			$this->getUser()->pingLimiter( 'request-import' ) ||
			$this->getUser()->pingLimiter( 'upload' )
		) {
			return Status::newFatal( 'actionthrottledtext' );
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$duplicate = $dbw->newSelectQueryBuilder()
			->select( ISQLPlatform::ALL_ROWS )
			->from( 'import_requests' )
			->where( [
				'request_reason' => $data['reason'],
				'request_status' => RequestStatus::Pending->value,
			] )
			->caller( __METHOD__ )
			->fetchRow();

		if ( (bool)$duplicate ) {
			return Status::newFatal( 'requestimport-duplicate-request' );
		}

		if ( $this->getConfig()->get( ConfigNames::EnableRemoteImports ) && ( $data['RemoteImport'] ?? false ) ) {
			return $this->submitRemote( $data, $dbw );
		}

		$timestamp = $dbw->timestamp();

		$imagesKey = $this->getImagesStashKey( $data );
		$images = $this->getImagesUpload( $imagesKey );
		if ( $images instanceof Status ) {
			return $images;
		}

		if ( $this->getConfig()->get( ConfigNames::EnableImageImports ) && !$this->hasXmlUpload( $data ) ) {
			return $images ?
				$this->submitImagesOnly( $data, $timestamp, $images, $imagesKey ) :
				Status::newFatal( 'requestimport-upload-nothing' );
		}
		$fileName = $data['target'] . '-' . $timestamp . '.xml';

		$request = $this->getRequest();
		$request->setVal( 'wpDestFile', $fileName );

		$stashKey = $this->useChunkedUploads() ? (string)( $data['UploadFileKey'] ?? '' ) : '';

		$parts = null;
		if ( $stashKey !== '' ) {
			if ( !UploadFromStash::isValidKey( $stashKey ) ) {
				return Status::newFatal( 'apierror-invalid-file-key' );
			}

			// Parts are not joined here, because that is a lot of work for a request that a person waits for.
			$stage = UploadBase::getSessionStatus( $this->getUser(), $stashKey )['stage'] ?? '';
			if ( $stage === ApiRequestImportUpload::STAGE_PARTS ) {
				$parts = new UploadedParts( $stashKey );
			} elseif ( $stage === 'uploading' ) {
				return Status::newFatal( 'requestimport-xml-parts-incomplete' );
			}
		}

		$verifyLater = true;
		$history = null;
		$requirements = [];

		if ( !$parts ) {
			if ( $stashKey !== '' ) {
				$uploadBase = new UploadFromStash( $this->getUser() );
				try {
					$uploadBase->initialize( $stashKey, $fileName );
				} catch ( UploadStashException $e ) {
					return Status::newFatal( 'uploadstash-exception', get_class( $e ), $e->getMessage() );
				}
			} else {
				$uploadBase = UploadBase::createFromRequest( $request, $data['UploadSourceType'] ?? 'File' );
			}

			if ( !$uploadBase->isEnabled() ) {
				return Status::newFatal( 'uploaddisabled' );
			}

			$permission = $uploadBase->isAllowed( $this->getUser() );
			if ( $permission !== true ) {
				throw new PermissionsError( $permission );
			}

			if ( $uploadBase->isEmptyFile() ) {
				return Status::newFatal( 'empty-file' );
			}

			$virus = $this->uploadVerification->detectVirus( $uploadBase->getTempPath() );
			if ( $virus ) {
				return Status::newFatal( 'uploadvirus', $virus );
			}

			$mime = $this->mimeAnalyzer->guessMimeType( $uploadBase->getTempPath() );
			if ( !in_array( $mime, $this->dumpProcessor->getAcceptedMimeTypes(), true ) ) {
				return Status::newFatal( 'filetype-mime-mismatch', 'xml', $mime );
			}

			// Archives, and files too big to check here, are checked by a job. The request waits
			// until then, and the file is kept apart from the ones that can be imported.
			$verifyLater = in_array( $mime, $this->dumpProcessor->getArchiveMimeTypes(), true ) ||
				$uploadBase->getFileSize() > DumpProcessor::INLINE_SIZE_LIMIT;

			if ( !$verifyLater ) {
				$processed = $this->dumpProcessor->process( $uploadBase->getTempPath(), null );
				if ( !$processed->isOK() ) {
					return $processed;
				}

				$result = $processed->getValue();
				'@phan-var DumpResult $result';
				$history = $result->history;
				$requirements = $result->requirements;
			}

			if ( $stashKey !== '' ) {
				$fileKey = $stashKey;
			} else {
				$status = $uploadBase->tryStashFile( $this->getUser() );
				if ( !$status->isGood() ) {
					return $status;
				}

				$stashFile = $status->getStatusValue()->getValue();
				'@phan-var UploadStashFile $stashFile';
				$fileKey = $stashFile->getFileKey();
			}

			$destination = $verifyLater ?
				$this->storage->getUnverifiedPath( $fileName ) :
				$this->storage->getPath( $fileName );

			$status = $this->publishStashedFile(
				$fileKey,
				$destination,
				$this->storage->getArchivePath( $fileName )
			);

			if ( !$status->isOK() ) {
				return $status;
			}
		}

		$imagesName = $data['target'] . '-' . $timestamp . '-images';
		if ( $images ) {
			$stashed = $this->publishImages( $images, $imagesName, $imagesKey );
			if ( !$stashed->isOK() ) {
				$backend = $this->storage->getBackend();
				$paths = [
					$this->storage->getUnverifiedPath( $fileName ),
					$this->storage->getPath( $fileName ),
				];

				foreach ( $paths as $path ) {
					$backend->quickDelete( [ 'src' => $path, 'ignoreMissingSource' => true ] );
				}

				return $stashed;
			}
		}

		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_requests' )
			->ignore()
			->row( [
				'request_source' => $data['source'],
				'request_target' => $data['target'],
				'request_reason' => $data['reason'],
				'request_status' => ( $verifyLater ? RequestStatus::Verifying : RequestStatus::Pending )->value,
				'request_history' => $history?->value,
				'request_actor' => $this->getUser()->getActorId(),
				'request_timestamp' => $timestamp,
				'request_type' => RequestType::Xml->value,
			] )
			->caller( __METHOD__ )
			->execute();

		$requestID = (string)$dbw->insertId();
		if ( $parts ) {
			// The job reads this, so it has to be there before the job is queued.
			$referenced = $this->setPartsReference( (int)$requestID, $parts );
			if ( !$referenced->isOK() ) {
				return $referenced;
			}
		}

		if ( $verifyLater ) {
			$this->queueVerification( $dbw, (int)$requestID );
		} else {
			$this->requestManager->loadFromID( (int)$requestID );
			$this->requestManager->setRequirements( $requirements );
			$this->attentionNotifier->notify( $this->requestManager );
		}

		$this->logRequest( $dbw, $data, $requestID );

		$imagesID = 0;
		if ( $images && (int)$requestID > 0 ) {
			$added = $this->addImagesRequest(
				$data,
				$timestamp,
				(int)$requestID,
				$images instanceof UploadedParts ? $images : null
			);
			$imagesID = $added->isOK() ? $added->getValue() : 0;
		}

		$this->showSuccess( (int)$requestID, $imagesID, ( $verifyLater ? 1 : 0 ) + ( $imagesID > 0 ? 1 : 0 ) );

		if ( $this->getConfig()->get( ConfigNames::UsersNotifiedOnAllRequests ) ) {
			$this->sendNotifications( $data['reason'], $requestID, $data['target'], $this->getUser() );
		}

		return Status::newGood();
	}

	private function logRequest( IDatabase $dbw, array $data, string $requestID ): void {
		$requestQueueLink = SpecialPage::getTitleValueFor( 'RequestImportQueue', $requestID );

		$logEntry = new ManualLogEntry( $this->getLogType( $data['target'] ), 'request' );

		$logEntry->setPerformer( $this->getUser() );
		$logEntry->setTarget( $requestQueueLink );
		$logEntry->setComment( $data['reason'] );

		$logEntry->setParameters(
			[
				'4::requestTarget' => $data['target'],
				'5:request-link:requestID' => (int)$requestID,
			]
		);

		$logID = $logEntry->insert( $dbw );
		$logEntry->publish( $logID );
	}

	/** Makes a request that imports the wiki at the source address, which has nothing uploaded for it. */
	private function submitRemote( array $data, IDatabase $dbw ): Status {
		$requested = [];
		foreach ( RemoteImportOptions::NAMES as $name ) {
			$requested[$name] = (bool)( $data["RemoteOption-$name"] ?? false );
		}

		foreach ( [ ...RemoteImportOptions::LIST_NAMES, ...RemoteImportOptions::ADDRESS_NAMES ] as $name ) {
			$requested[$name] = (string)( $data["RemoteOption-$name"] ?? '' );
		}

		if ( $requested['clearwiki'] && trim( (string)( $data['RemoteClearConfirm'] ?? '' ) ) !== $data['target'] ) {
			return Status::newFatal( 'requestimport-remote-clear-unconfirmed' );
		}

		$submitted = $this->remoteSubmitter->submit(
			$this->getUser(),
			$data['source'],
			$data['target'],
			$data['reason'],
			RemoteImportOptions::fromArray( $requested ),
			RemoteCredentials::fromInput(
				(string)( $data['RemoteUsername'] ?? '' ),
				(string)( $data['RemotePassword'] ?? '' )
			)
		);

		if ( !$submitted->isOK() ) {
			return $submitted;
		}

		$requestID = (string)$submitted->getValue();
		$this->logRequest( $dbw, $data, $requestID );

		// The requester is told now if they need rights for the pages of the wiki, so that they can get them first.
		$this->requestManager->loadFromID( (int)$requestID );
		$this->attentionNotifier->notify( $this->requestManager );

		$this->showSuccess( (int)$requestID, 0, 0 );

		if ( $this->getConfig()->get( ConfigNames::UsersNotifiedOnAllRequests ) ) {
			$this->sendNotifications( $data['reason'], $requestID, $data['target'], $this->getUser() );
		}

		return Status::newGood();
	}

	private function hasXmlUpload( array $data ): bool {
		if ( $this->useChunkedUploads() && (string)( $data['UploadFileKey'] ?? '' ) !== '' ) {
			return true;
		}

		if ( ( $data['UploadSourceType'] ?? 'File' ) === 'Url' ) {
			return true;
		}

		$upload = $this->getRequest()->getUpload( 'wpUploadFile' );
		return $upload->exists() && $upload->getError() !== UPLOAD_ERR_NO_FILE;
	}

	/** A request for images that has no XML request to be linked to. */
	private function submitImagesOnly(
		array $data,
		string $timestamp,
		UploadBase|UploadedParts $images,
		string $stashKey
	): Status {
		$stashed = $this->publishImages( $images, $data['target'] . '-' . $timestamp . '-images', $stashKey );
		if ( !$stashed->isOK() ) {
			return $stashed;
		}

		$added = $this->addImagesRequest(
			$data,
			$timestamp,
			null,
			$images instanceof UploadedParts ? $images : null
		);
		if ( !$added->isOK() ) {
			return $added;
		}

		$requestID = $added->getValue();

		$this->showSuccess( $requestID, 0, 1 );

		if ( $this->getConfig()->get( ConfigNames::UsersNotifiedOnAllRequests ) ) {
			$this->sendNotifications( $data['reason'], (string)$requestID, $data['target'], $this->getUser() );
		}

		return Status::newGood();
	}

	/** The key of an archive of images that was uploaded in parts, or an empty string if there is none. */
	private function getImagesStashKey( array $data ): string {
		if ( !$this->useChunkedUploads() || !$this->getConfig()->get( ConfigNames::EnableImageImports ) ) {
			return '';
		}

		return (string)( $data['UploadImagesFileKey'] ?? '' );
	}

	/**
	 * @param string $stashKey The key of the archive if it was uploaded in parts.
	 * @return UploadBase|UploadedParts|Status|null The upload of the images archive, the parts that it was
	 *  uploaded in, a status with the problem if it cannot be used, or null if there is none.
	 * @throws PermissionsError
	 */
	private function getImagesUpload( string $stashKey ): UploadBase|UploadedParts|Status|null {
		if ( !$this->getConfig()->get( ConfigNames::EnableImageImports ) ) {
			return null;
		}

		if ( $stashKey !== '' ) {
			if ( !UploadFromStash::isValidKey( $stashKey ) ) {
				return Status::newFatal( 'apierror-invalid-file-key' );
			}

			// Parts are not joined here, because that is a lot of work for a request that a person waits for.
			$progress = UploadBase::getSessionStatus( $this->getUser(), $stashKey );
			if ( ( $progress['stage'] ?? '' ) === ApiRequestImportUpload::STAGE_PARTS ) {
				return new UploadedParts( $stashKey );
			}

			if ( ( $progress['stage'] ?? '' ) === 'uploading' ) {
				return Status::newFatal( 'requestimport-images-parts-incomplete' );
			}

			$uploadBase = new UploadFromStash( $this->getUser() );
			try {
				$uploadBase->initialize( $stashKey, 'requestimport.archive' );
			} catch ( UploadStashException $e ) {
				return Status::newFatal( 'uploadstash-exception', get_class( $e ), $e->getMessage() );
			}
		} else {
			$upload = $this->getRequest()->getUpload( 'wpUploadImages' );
			if ( !$upload->exists() || $upload->getError() === UPLOAD_ERR_NO_FILE ) {
				return null;
			}

			$uploadBase = new UploadFromFile();
			$uploadBase->initialize( $upload->getName() ?? '', $upload );
		}

		if ( !$uploadBase->isEnabled() ) {
			return Status::newFatal( 'uploaddisabled' );
		}

		$permission = $uploadBase->isAllowed( $this->getUser() );
		if ( $permission !== true ) {
			throw new PermissionsError( $permission );
		}

		if ( $uploadBase->isEmptyFile() ) {
			return Status::newFatal( 'empty-file' );
		}

		$virus = $this->uploadVerification->detectVirus( $uploadBase->getTempPath() );
		if ( $virus ) {
			return Status::newFatal( 'uploadvirus', $virus );
		}

		$mime = $this->mimeAnalyzer->guessMimeType( $uploadBase->getTempPath() );
		if ( !in_array( $mime, $this->dumpProcessor->getArchiveMimeTypes(), true ) ) {
			return Status::newFatal( 'requestimport-images-not-archive' );
		}

		return $uploadBase;
	}

	/** The archive always waits for the job that checks it, then goes where the images import reads it from. */
	private function publishImages(
		UploadBase|UploadedParts $uploadBase,
		string $imagesName,
		string $stashKey
	): Status {
		if ( $uploadBase instanceof UploadedParts ) {
			return Status::newGood();
		}

		if ( $stashKey !== '' ) {
			$fileKey = $stashKey;
		} else {
			$status = $uploadBase->tryStashFile( $this->getUser() );
			if ( !$status->isGood() ) {
				return $status;
			}

			$stashFile = $status->getStatusValue()->getValue();
			'@phan-var UploadStashFile $stashFile';
			$fileKey = $stashFile->getFileKey();
		}

		return $this->publishStashedFile(
			$fileKey,
			$this->storage->getUnverifiedPath( $imagesName ),
			$this->storage->getArchivePath( $imagesName )
		);
	}

	/** Stores a file of the upload stash, which is removed from the stash once it is stored. */
	private function publishStashedFile( string $fileKey, string $destination, string $archive ): Status {
		$uploadStash = new UploadStash( $this->repoGroup->getLocalRepo(), $this->getUser() );
		try {
			$path = $uploadStash->getFile( $fileKey )->getLocalRefPath();
		} catch ( UploadStashException $e ) {
			return Status::newFatal( 'uploadstash-exception', get_class( $e ), $e->getMessage() );
		}

		if ( $path === false ) {
			return Status::newFatal( 'requestimport-verify-missing' );
		}

		$status = $this->storage->publishLocalFile( $path, $destination, $archive );
		if ( $status->isOK() ) {
			$uploadStash->removeFile( $fileKey );
		}

		return $status;
	}

	/**
	 * Queues the check of a request once the request is committed. A job that runs before that cannot
	 * see the request, and would be dropped without checking anything.
	 */
	private function queueVerification( IDatabase $dbw, int $requestID ): void {
		$dbw->onTransactionCommitOrIdle(
			function () use ( $requestID ): void {
				$this->jobQueueGroup->push(
					new JobSpecification( ProcessUploadJob::JOB_NAME, [ 'requestid' => $requestID ] )
				);
			},
			__METHOD__
		);
	}

	/**
	 * Notes the uploaded parts of a request, and removes the request again if that does not work,
	 * so that it is not left without a file.
	 */
	private function setPartsReference( int $requestID, UploadedParts $parts ): Status {
		if ( $requestID <= 0 ) {
			return Status::newFatal( 'requestimport-duplicate-request' );
		}

		$this->requestManager->loadFromID( $requestID );
		$referenced = $this->requestManager->setPartsReference( $parts->fileKey, $this->getUser()->getId() );
		if ( $referenced->isOK() ) {
			return $referenced;
		}

		// Roll back the row so it is not left without a file.
		$this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN )
			->newDeleteQueryBuilder()
			->deleteFrom( 'import_requests' )
			->where( [ 'request_id' => $requestID ] )
			->caller( __METHOD__ )
			->execute();

		return $referenced;
	}

	/**
	 * Adds the request for an archive of images, linked to the XML request that it was uploaded with, if any.
	 *
	 * @return Status<int> The ID of the new request, or why it could not be added.
	 */
	private function addImagesRequest( array $data, string $timestamp, ?int $linkedID, ?UploadedParts $parts ): Status {
		$dbw = $this->connectionProvider->getPrimaryDatabase( RequestManager::VIRTUAL_DOMAIN );
		$dbw->newInsertQueryBuilder()
			->insertInto( 'import_requests' )
			->ignore()
			->row( [
				'request_source' => $data['source'],
				'request_target' => $data['target'],
				'request_reason' => $data['reason'],
				'request_status' => RequestStatus::Verifying->value,
				'request_actor' => $this->getUser()->getActorId(),
				'request_timestamp' => $timestamp,
				'request_type' => RequestType::Images->value,
				'request_linked_id' => $linkedID,
				'request_skip_dupes' => (int)( $data['SkipDupes'] ?? false ),
			] )
			->caller( __METHOD__ )
			->execute();

		$requestID = $dbw->insertId();
		if ( $requestID <= 0 ) {
			return Status::newFatal( 'requestimport-duplicate-request' );
		}

		// The job reads this, so it has to be there before the job is queued.
		if ( $parts ) {
			$referenced = $this->setPartsReference( $requestID, $parts );
			if ( !$referenced->isOK() ) {
				return $referenced;
			}
		}

		$this->queueVerification( $dbw, $requestID );

		$requestQueueLink = SpecialPage::getTitleValueFor( 'RequestImportQueue', (string)$requestID );

		$logEntry = new ManualLogEntry( $this->getLogType( $data['target'] ), 'request' );
		$logEntry->setPerformer( $this->getUser() );
		$logEntry->setTarget( $requestQueueLink );
		$logEntry->setComment( $data['reason'] );
		$logEntry->setParameters( [
			'4::requestTarget' => $data['target'],
			'5:request-link:requestID' => $requestID,
		] );

		$logID = $logEntry->insert( $dbw );
		$logEntry->publish( $logID );

		return Status::newGood( $requestID );
	}

	/**
	 * @param int $requestID The request that was submitted.
	 * @param int $imagesID The linked request for the images, or 0 if there is none.
	 * @param int $verifying How many of the uploaded files are checked in the background.
	 */
	private function showSuccess( int $requestID, int $imagesID, int $verifying ): void {
		$requestLink = $this->makeRequestLink( $requestID );
		$message = $imagesID > 0 ?
			$this->msg( 'requestimport-success-both' )->rawParams( $requestLink, $this->makeRequestLink( $imagesID ) ) :
			$this->msg( 'requestimport-success' )->rawParams( $requestLink );

		$this->getOutput()->addHTML( Html::successBox( $message->escaped() ) );

		if ( $verifying > 0 ) {
			$this->getOutput()->addHTML( Html::noticeBox(
				$this->msg( 'requestimport-success-verifying' )->numParams( $verifying )->escaped(),
				''
			) );
		}
	}

	private function makeRequestLink( int $requestID ): string {
		return $this->getLinkRenderer()->makeLink(
			SpecialPage::getTitleValueFor( 'RequestImportQueue', (string)$requestID ),
			"#$requestID"
		);
	}

	/** @return list<Message> */
	private function getUploadHelp(): array {
		$formats = $this->dumpProcessor->getArchiveFormats();

		$names = [];
		$tarExtensions = [];
		foreach ( $formats as $format ) {
			$names[] = self::FORMAT_NAMES[$format];
			array_push( $tarExtensions, ...( self::COMPRESSED_TAR_EXTENSIONS[$format] ?? [] ) );
		}

		$language = $this->getLanguage();
		$help = [
			$this->msg( 'requestimport-help-upload-xml' ),
			$this->msg( 'requestimport-help-upload-xml-types' )->params(
				$language->listToText( $names ),
				$language->listToText( $tarExtensions )
			),
		];

		if ( $this->getConfig()->get( ConfigNames::EnableHistoryDetection ) ) {
			$help[] = $this->msg( 'requestimport-help-upload-xml-history' );
		}

		return $help;
	}

	private function useChunkedUploads(): bool {
		return (bool)$this->getConfig()->get( ConfigNames::EnableChunkedUploads );
	}

	private function addChunkedUploadModule(): void {
		$out = $this->getOutput();
		$out->addModules( [ 'ext.requestimport.chunkedupload' ] );
		$maxSize = RequestImportUploadFromChunks::getMaxUploadSize();
		$maxPhpSize = UploadBase::getMaxPhpUploadSize();

		$out->addJsConfigVars( 'wgRequestImportChunkedUpload', [
			'maxUploadSize' => $maxSize < PHP_INT_MAX ? $maxSize : null,
			'maxPhpUploadSize' => $maxPhpSize,
			'maxDirectUploadSize' => $this->getMaxDirectUploadSize( $maxPhpSize ),
			'minChunkSize' => ApiUpload::getMinUploadChunkSize( $this->getConfig() ),
			'type' => 'xml',
			'images' => (bool)$this->getConfig()->get( ConfigNames::EnableImageImports ),
		] );
	}

	private function getMaxDirectUploadSize( int $maxPhpSize ): int {
		$limit = min( $maxPhpSize, UploadBase::getMaxUploadSize( 'file' ) );
		$threshold = $this->getConfig()->get( ConfigNames::ChunkedUploadThreshold );

		return $threshold === null ? $limit : min( $limit, max( 1, (int)$threshold ) );
	}

	public function getLogType( string $target ): string {
		if ( !$this->moduleFactory?->isEnabled( 'core' ) ) {
			return 'requestimport';
		}

		$mwCore = $this->moduleFactory->core( $target );
		if ( !$mwCore->isEnabled( 'private-wikis' ) ) {
			return 'requestimport';
		}

		return $mwCore->isPrivate() ? 'requestimportprivate' : 'requestimport';
	}

	public function sendNotifications(
		string $reason,
		string $requestID,
		string $target,
		UserIdentity $requester
	): void {
		$notifiedUsers = array_filter(
			array_map(
				fn ( string $userName ): ?User => $this->userFactory->newFromName( $userName ),
				$this->getConfig()->get( ConfigNames::UsersNotifiedOnAllRequests )
			)
		);

		$isPrivate = $this->getLogType( $target ) === 'requestimportprivate';
		$receivers = array_values( array_filter(
			$notifiedUsers,
			static fn ( User $receiver ): bool => $receiver->isAllowed( 'handle-import-requests' ) &&
				( !$isPrivate || $receiver->isAllowed( 'view-private-import-requests' ) )
		) );

		if ( !$receivers ) {
			return;
		}

		$requestLink = SpecialPage::getTitleFor( 'RequestImportQueue', $requestID )->getFullURL();
		$this->notificationService->notify(
			new RequestNotification( 'requestimport-new-request', $requester, [
				'request-id' => $requestID,
				'request-url' => $requestLink,
				'reason' => $reason,
				'requester' => $requester->getName(),
				'target' => $target,
			] ),
			new RecipientSet( $receivers )
		);
	}

	public function isValidDatabase( ?string $target ): Message|true {
		if ( !in_array( $target, $this->getConfig()->get( MainConfigNames::LocalDatabases ), true ) ) {
			return $this->msg( 'requestimport-invalid-target' );
		}

		return true;
	}

	public function isValidReason( ?string $reason ): Message|true {
		if ( !$reason || ctype_space( $reason ) ) {
			return $this->msg( 'htmlform-required' );
		}

		return true;
	}

	/** @throws ErrorPageError|PermissionsError|UserBlockedError */
	public function checkPermissions(): void {
		parent::checkPermissions();

		$user = $this->getUser();
		$permissionRequired = UploadBase::isAllowed( $user );
		if ( $permissionRequired !== true ) {
			throw new PermissionsError( $permissionRequired );
		}

		$block = $user->getBlock();
		if (
			$block && (
				$user->isBlockedFromUpload() ||
				$block->appliesToRight( 'request-import' )
			)
		) {
			throw new UserBlockedError( $block );
		}

		$this->checkReadOnly();
		if ( !UploadBase::isEnabled() ) {
			throw new ErrorPageError( 'uploaddisabled', 'uploaddisabledtext' );
		}
	}

	/** @inheritDoc */
	protected function getDisplayFormat(): string {
		return 'ooui';
	}

	/** @inheritDoc */
	protected function getGroupName(): string {
		return 'other';
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'request-import';
	}
}
