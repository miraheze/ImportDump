<?php

/**
 * The steps of showing who a user is by an edit on the wiki that they were imported from come from the
 * MigrateUserAccount extension of Weird Gloop, which is licensed under the GPL version 3 or later:
 * https://github.com/weirdgloop/mediawiki-extensions-MigrateUserAccount
 *
 * @license GPL-3.0-or-later
 */

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Specials;

use MediaWiki\Exception\ErrorPageError;
use MediaWiki\Html\Html;
use MediaWiki\HTMLForm\HTMLForm;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Status\Status;
use Miraheze\RequestImport\Claim\ClaimService;
use Miraheze\RequestImport\Claim\ClaimTarget;
use StatusValue;
use function is_string;
use function trim;

/** Lets a user take over the account that an import made for them. */
class SpecialClaimImportedAccount extends SpecialPage {

	private const string TOKEN_SALT = 'requestimport-claim';

	public function __construct(
		private readonly ClaimService $claimService,
	) {
		parent::__construct( 'ClaimImportedAccount' );
	}

	/**
	 * @param ?string $subPage The name to fill in, if the link has one.
	 * @throws ErrorPageError
	 */
	public function execute( $subPage ): void {
		$this->setHeaders();
		$this->checkReadOnly();

		$out = $this->getOutput();
		$out->disableClientCache();
		$out->enableOOUI();
		$out->disallowUserJs();

		$user = $this->getUser();
		if ( $user->isNamed() ) {
			throw new ErrorPageError( 'claimimportedaccount', 'requestimport-claim-error-loggedin' );
		}

		if ( !$this->claimService->hasClaimable() ) {
			throw new ErrorPageError( 'claimimportedaccount', 'requestimport-claim-error-none' );
		}

		$session = $this->getRequest()->getSession();
		$session->persist();

		$out->addWikiMsg( 'requestimport-claim-help' );

		$request = $this->getRequest();
		$name = trim( $request->getText( 'wpusername' ) );
		if ( !$request->wasPosted() || $name === '' ) {
			$this->showNameForm( (string)$subPage );
			return;
		}

		if ( $user->pingLimiter( 'requestimport-claim' ) ) {
			$out->addHTML( Html::errorBox( $this->msg( 'requestimport-claim-error-limit' )->parse() ) );
			return;
		}

		$found = $this->claimService->findClaim( $name );
		if ( !$found->isGood() ) {
			$out->addHTML( Html::errorBox( $this->msg( $found->getMessages()[0] )->parse() ) );
			$this->showNameForm( $name );
			return;
		}

		$target = $found->getValue();
		$verified = $this->claimService->verify( $target, $session );
		if ( !$verified->isGood() ) {
			$this->showTokenInstructions(
				$target,
				$this->claimService->getCurrentToken( $target, $session ),
				$verified
			);

			return;
		}

		$this->showClaimForm( $target );
	}

	private function showNameForm( string $name ): void {
		HTMLForm::factory( 'ooui', [
			'username' => [
				'type' => 'text',
				'label-message' => 'requestimport-claim-form-username',
				'help-message' => 'requestimport-claim-form-username-help',
				'default' => $name,
				'required' => true,
			],
		], $this->getContext() )
			->setFormIdentifier( 'name' )
			->setSubmitCallback( static fn (): bool => false )
			->show();
	}

	private function showTokenInstructions( ClaimTarget $target, string $token, StatusValue $verified ): void {
		$out = $this->getOutput();
		$request = $this->getRequest();

		// The form was sent again to check, so it did not work.
		if ( $request->getVal( 'wpFormIdentifier' ) === 'token' ) {
			$out->addHTML( Html::errorBox( $this->msg( $verified->getMessages()[0] )->parse() ) );
		}

		$out->addHTML(
			Html::rawElement( 'div', [ 'class' => 'mw-requestimport-claim-token' ],
				Html::rawElement( 'h3', [], $this->msg( 'requestimport-claim-token-title' )
					->params( $this->claimService->getRemoteName( $target ) )
					->rawParams( Html::element( 'code', [], $token ) )
					->parse() ) .
				$this->msg( 'requestimport-claim-token-help' )
					->params( $this->claimService->getRemoteUrl( $target ) )
					->parseAsBlock()
			)
		);

		HTMLForm::factory( 'ooui', [
			'username' => [ 'type' => 'hidden', 'default' => $this->claimService->getRemoteName( $target ) ],
		], $this->getContext() )
			->setFormIdentifier( 'token' )
			->setSubmitTextMsg( 'requestimport-claim-token-button' )
			->setSubmitCallback( static fn (): false => false )
			->show();
	}

	private function showClaimForm( ClaimTarget $target ): void {
		$fields = [
			'username' => [ 'type' => 'hidden', 'default' => $this->claimService->getRemoteName( $target ) ],
			'claimtoken' => [
				'type' => 'hidden',
				'default' => $this->getRequest()->getSession()->getToken( self::TOKEN_SALT )->toString(),
			],
			'password' => [
				'type' => 'password',
				'label-message' => 'requestimport-claim-form-password',
				'required' => true,
			],
			'confirmpassword' => [
				'type' => 'password',
				'label-message' => 'requestimport-claim-form-confirm-password',
				'required' => true,
			],
		];

		if ( $this->claimService->needsNewName( $target ) ) {
			$fields['newusername'] = [
				'type' => 'text',
				'label-message' => 'requestimport-claim-form-newusername',
				'help-message' => [
					'requestimport-claim-form-newusername-help',
					$this->claimService->getRemoteName( $target ),
				],
				'required' => true,
			];
		}

		$form = HTMLForm::factory( 'ooui', $fields, $this->getContext() )
			->setFormIdentifier( 'claim' )
			->setSubmitCallback( fn ( array $data ): Status => $this->claim( $target, $data ) );

		// The form checks the token of the edit before it takes over the account.
		$result = $form->show();
		if ( $result instanceof Status && $result->isGood() ) {
			$name = (string)( $result->value ?? '' );
			$message = $this->claimService->isRenaming( $name ) ?
				'requestimport-claim-success-renaming' :
				'requestimport-claim-success';

			$this->getOutput()->addHTML( Html::successBox( $this->msg( $message )->params( $name )->parse() ) );
		}
	}

	/**
	 * @param ClaimTarget $target
	 * @param array<string, mixed> $data
	 */
	private function claim( ClaimTarget $target, array $data ): Status {
		// The form is not checked with an edit token as visitors that are logged out have none that is secret. A
		// hidden field is given its default when the request leaves it out, so the token is read from the request.
		$sent = $this->getRequest()->getRawVal( 'wpclaimtoken' );
		$token = $this->getRequest()->getSession()->getToken( self::TOKEN_SALT );
		if ( !is_string( $sent ) || !$token->match( $sent ) ) {
			return Status::newFatal( 'sessionfailure' );
		}

		if ( $data['password'] !== $data['confirmpassword'] ) {
			return Status::newFatal( 'requestimport-claim-error-password-mismatch' );
		}

		$result = $this->claimService->claim(
			$target,
			(string)$data['password'],
			(string)( $data['newusername'] ?? '' )
		);

		return $result->isGood() ? Status::newGood( $result->getValue() ) : Status::wrap( $result );
	}

	/** @inheritDoc */
	public function isListed(): bool {
		return $this->claimService->hasClaimable();
	}

	/** @inheritDoc */
	public function doesWrites(): true {
		return true;
	}

	/** @inheritDoc */
	protected function getGroupName(): string {
		return 'login';
	}
}
