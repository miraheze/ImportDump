<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Viewer;

use MediaWiki\Config\Config;
use MediaWiki\Context\IContextSource;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\Permissions\Authority;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\User;
use Miraheze\RequestImport\Notices\ActionOutcomeNotices;
use Miraheze\RequestImport\Notices\FileNotices;
use Miraheze\RequestImport\Notices\HistoryNotices;
use Miraheze\RequestImport\Notices\LinkedNotices;
use Miraheze\RequestImport\Notices\LockedNotices;
use Miraheze\RequestImport\Notices\NoticeCollector;
use Miraheze\RequestImport\Notices\NoticeResult;
use Miraheze\RequestImport\Notices\NoticeRole;
use Miraheze\RequestImport\Notices\PartialHistoryNotices;
use Miraheze\RequestImport\Notices\RequesterNotices;
use Miraheze\RequestImport\Notices\RequestNotice;
use Miraheze\RequestImport\Notices\RequiredRightsNotices;
use Miraheze\RequestImport\Notices\RequirementNotices;
use Miraheze\RequestImport\Notices\SkippedImageNotices;
use Miraheze\RequestImport\Notices\TargetNotices;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use Miraheze\RequestImport\Requirements\ExtensionNames;
use OOUI\HtmlSnippet;
use OOUI\MessageWidget;
use OOUI\ProgressBarWidget;
use function json_encode;

class RequestViewer {

	private readonly ActionOutcomeNotices $outcomes;
	private readonly RequestFormBuilder $formBuilder;
	private readonly RequestSubmitHandler $submitHandler;

	public function __construct(
		private readonly Config $config,
		private readonly IContextSource $context,
		private readonly ExtensionNames $extensionNames,
		private readonly RequestManager $requestManager,
	) {
		$this->outcomes = new ActionOutcomeNotices();
		$this->formBuilder = new RequestFormBuilder( $config, $context, $requestManager );
		$this->submitHandler = new RequestSubmitHandler( $config, $context, $requestManager, $this->outcomes );
	}

	public function getFormDescriptor(): array {
		$authority = $this->context->getAuthority();

		if ( !$this->requestManager->isViewableBy( $authority ) ) {
			$this->context->getOutput()->addHTML(
				Html::errorBox( $this->context->msg( 'requestimport-private' )->escaped() )
			);

			return [];
		}

		if ( !$authority->isAllowed( 'handle-import-requests' ) && $this->requestManager->hasFileExpired() ) {
			$this->context->getOutput()->addHTML( Html::noticeBox(
				FileNotices::getExpiredInfo( $this->requestManager, $this->context ),
				''
			) );
		}

		$this->context->getOutput()->enableOOUI();

		$noticeResult = $this->collectNotices();

		$requestStatus = $this->requestManager->getStatus();
		if ( $requestStatus === RequestStatus::Verifying ) {
			$this->addVerificationProgress();
		} elseif ( $requestStatus->isRunning() || $this->showsFinishedPanel( $requestStatus ) ) {
			$this->addImportPanel();
		}

		return $this->formBuilder->build( $noticeResult, $this->renderNotices( $noticeResult->notices ) );
	}

	/** Whether a request that is over still shows its steps, which a wiki imported from its address does. */
	private function showsFinishedPanel( RequestStatus $status ): bool {
		return $this->requestManager->getType() === RequestType::Remote && (
			$status === RequestStatus::Complete ||
			$status === RequestStatus::Partial ||
			$status === RequestStatus::Failed
		);
	}

	/** Shows how far the check of the uploaded file has come. The script keeps the bar up to date. */
	private function addVerificationProgress(): void {
		$out = $this->context->getOutput();
		$out->enableOOUI();
		$out->addModules( [ 'ext.requestimport.progress' ] );

		$progress = $this->requestManager->getVerificationProgress();
		$percent = $progress['percent'] ?? null;

		// Messages that can be used here:
		// * requestimport-verification-checking
		// * requestimport-verification-extracting
		// * requestimport-verification-joining
		// * requestimport-verification-storing
		// * requestimport-verification-waiting
		$label = $this->context->msg(
			'requestimport-verification-' . ( $progress['stage'] ?? 'waiting' )
		)->text();

		if ( $percent !== null ) {
			$label = $this->context->msg( 'requestimport-verification-label' )
				->plaintextParams( $label )
				->numParams( $percent )
				->text();
		}

		$bar = new ProgressBarWidget( [
			'progress' => $percent ?? false,
			'id' => 'ext-requestimport-verification-bar',
		] );
		$bar->setInfusable( true );

		$out->addHTML( Html::rawElement(
			'div',
			[
				'class' => 'ext-requestimport-verification',
				'data-request-id' => $this->requestManager->getID(),
			],
			Html::element( 'p', [ 'class' => 'ext-requestimport-verification-label' ], $label ) .
			$bar->toString()
		) );
	}

	/** Shows which stage the import is on and how far it has come. The script keeps it up to date. */
	private function addImportPanel(): void {
		$out = $this->context->getOutput();
		$out->addModules( [ 'ext.requestimport.importprogress' ] );

		$status = $this->requestManager->getStatus();
		$stage = $this->requestManager->getStage();
		$pages = $this->requestManager->getImportPages();
		$remote = $this->requestManager->getRemoteRequest();
		$id = $this->requestManager->getID();

		$stages = [];
		foreach ( $this->requestManager->getStages() as $name ) {
			$stages[] = [
				'key' => $name->value,
				'label' => $this->context->msg( $name->getLabelKey() )->text(),
			];
		}

		$syncUrl = null;
		if ( $remote !== null && !$status->isRunning() && $this->context->getUser()->isRegistered() ) {
			$syncUrl = SpecialPage::getTitleFor( 'RequestImport' )->getFullURL( [
				'remote' => '1',
				'source' => $remote->apiUrl,
				'target' => $this->requestManager->getTarget(),
			] );
		}

		$outputUrl = null;
		if (
			$remote !== null &&
			$this->context->getAuthority()->isAllowed( 'handle-import-requests' )
		) {
			$outputUrl = '#mw-section-output';
		}

		$config = [
			'requestId' => $id,
			'status' => $status->value,
			'statusLabel' => $this->context->msg( $status->getLabelKey() )->text(),
			'title' => $this->context->msg( 'requestimport-panel-title' )->numParams( $id )->text(),
			'stages' => $stages,
			'preflight' => $remote !== null,
			'stage' => $stage?->value,
			'percent' => $this->requestManager->getImportPercent(),
			'done' => $pages['done'] ?? null,
			'total' => $pages['total'] ?? null,
			'syncUrl' => $syncUrl,
			'outputUrl' => $outputUrl,
		];

		// What is shown without scripts, which also shows until the script has made the panel.
		$fallback = $stage === null ?
			$this->context->msg( 'requestimport-import-waiting' )->text() :
			$this->context->msg( $stage->getLabelKey() )->text();

		$out->addHTML( Html::rawElement(
			'div',
			[
				'class' => 'ext-requestimport-import',
				'data-config' => json_encode( $config ),
			],
			Html::element( 'p', [], $fallback )
		) );
	}

	private function collectNotices(): NoticeResult {
		$role = $this->getNoticeRole( $this->context->getAuthority(), $this->context->getUser() );
		return $this->getNoticeCollector()->collect(
			$this->requestManager,
			$this->context,
			$this->requestManager->getStatus(),
			role: $role,
			hasTargetAccess: $role === NoticeRole::Requester &&
				$this->requestManager->requesterHasTargetAccess()
		);
	}

	/** Collected again every time, so that it shows the state after a submitted action. */
	private function renderTopNotices(): string {
		$notices = $this->collectNotices()->topNotices;
		if ( !$notices ) {
			return '';
		}

		return Html::rawElement(
			'div',
			[ 'class' => 'ext-requestimport-notices' ],
			$this->renderNotices( $notices )
		);
	}

	private function getNoticeRole( Authority $authority, User $user ): NoticeRole {
		if ( $authority->isAllowed( 'handle-import-requests' ) ) {
			return NoticeRole::Handler;
		}

		return $user->getActorId() === $this->requestManager->getRequester()->getActorId() ?
			NoticeRole::Requester :
			NoticeRole::Viewer;
	}

	private function getNoticeCollector(): NoticeCollector {
		return new NoticeCollector( [
			new FileNotices( $this->config ),
			new TargetNotices(),
			new HistoryNotices(),
			new PartialHistoryNotices(),
			new SkippedImageNotices(),
			new RequiredRightsNotices(),
			new LockedNotices(),
			new LinkedNotices(),
			$this->outcomes,
			new RequirementNotices( $this->extensionNames ),
			new RequesterNotices(),
		] );
	}

	/** @param RequestNotice[] $notices */
	private function renderNotices( array $notices ): string {
		$html = '';
		foreach ( $notices as $notice ) {
			$html .= new MessageWidget( [
				'label' => new HtmlSnippet( $notice->html ),
				'type' => $notice->severity->value,
				'classes' => [ 'ext-requestimport-notice' ],
			] );
		}

		return $html;
	}

	public function getForm( int $requestID ): ?OOUIHTMLFormTabs {
		$this->requestManager->loadFromID( $requestID );
		$out = $this->context->getOutput();
		if ( $requestID === 0 || !$this->requestManager->exists() ) {
			$out->addHTML(
				Html::errorBox( $this->context->msg( 'requestimport-unknown' )->escaped() )
			);

			return null;
		}

		$out->addModules( [ 'ext.requestimport.oouiform' ] );
		$out->addModuleStyles( [ 'ext.requestimport.oouiform.styles' ] );
		$out->addModuleStyles( [ 'oojs-ui-widgets.styles' ] );

		$formDescriptor = $this->getFormDescriptor();
		$htmlForm = new OOUIHTMLFormTabs( $formDescriptor, $this->context, 'requestimport-section' );

		$htmlForm->setNoticesRenderer( fn (): string => $this->renderTopNotices() );
		$htmlForm->setId( 'requestimport-request-viewer' );
		$htmlForm->suppressDefaultSubmit();
		$htmlForm->setSubmitCallback(
			function ( array $formData, HTMLForm $form ) {
				return $this->submitHandler->submit( $formData, $form );
			}
		);

		return $htmlForm;
	}
}
