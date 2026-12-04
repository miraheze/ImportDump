<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Specials;

use MediaWiki\Exception\ErrorPageError;
use MediaWiki\MainConfigNames;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Session\Session;
use MediaWiki\Tests\Specials\SpecialPageTestBase;
use Miraheze\RequestImport\Claim\ClaimService;
use Miraheze\RequestImport\Claim\ClaimTarget;
use Miraheze\RequestImport\Specials\SpecialClaimImportedAccount;
use StatusValue;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @coversDefaultClass \Miraheze\RequestImport\Specials\SpecialClaimImportedAccount
 */
class SpecialClaimImportedAccountTest extends SpecialPageTestBase {

	private const string SOURCE = 'https://example.org/w/api.php';

	private ClaimService $claimService;

	/** @inheritDoc */
	protected function newSpecialPage(): SpecialClaimImportedAccount {
		return new SpecialClaimImportedAccount( $this->claimService );
	}

	protected function setUp(): void {
		parent::setUp();

		$this->claimService = $this->createMock( ClaimService::class );
		$this->claimService->method( 'hasClaimable' )->willReturn( true );
		$this->claimService->method( 'getRemoteName' )->willReturn( 'Alice' );
		$this->claimService->method( 'getRemoteUrl' )->willReturn( 'https://example.org/wiki/User:Alice' );
		$this->claimService->method( 'getCurrentToken' )->willReturn( 'abc123' );
	}

	private function newTarget(): ClaimTarget {
		return new ClaimTarget( $this->getMutableTestUser()->getUser(), self::SOURCE, 7 );
	}

	/** Makes the service know the account, so that the name that is sent is found. */
	private function findsTarget( ClaimTarget $target ): void {
		$this->claimService->method( 'findClaim' )->willReturn( StatusValue::newGood( $target ) );
	}

	private function newSession(): Session {
		return $this->getServiceContainer()->getSessionManager()->getEmptySession();
	}

	/**
	 * @param array<string, string> $data
	 * @param bool $posted
	 * @param Session $session
	 * @return string The page.
	 */
	private function show( array $data, bool $posted, Session $session ): string {
		$request = new FauxRequest( $data, $posted, $session );
		[ $html ] = $this->executeSpecialPage( '', $request, 'qqx' );

		return $html;
	}

	/**
	 * @param Session $session
	 * @param array<string, string> $extra
	 * @return array<string, string>
	 */
	private function newClaimData( Session $session, array $extra ): array {
		return $extra + [
			'wpFormIdentifier' => 'claim',
			'wpEditToken' => '+\\',
			'wpusername' => 'Alice',
			'wpclaimtoken' => $session->getToken( 'requestimport-claim' )->toString(),
			'wppassword' => 'a long password',
			'wpconfirmpassword' => 'a long password',
		];
	}

	/** @covers ::__construct */
	public function testConstructor(): void {
		$this->assertInstanceOf( SpecialClaimImportedAccount::class, $this->newSpecialPage() );
	}

	/** @covers ::execute */
	public function testUserWithAnAccountIsRefused(): void {
		try {
			$this->executeSpecialPage( '', null, 'qqx', $this->getTestUser()->getAuthority() );
			$this->fail( 'An error page was expected.' );
		} catch ( ErrorPageError $e ) {
			$this->assertSame( 'requestimport-claim-error-loggedin', $e->getMessageObject()->getKey() );
		}
	}

	/** @covers ::execute */
	public function testNothingToClaimIsRefused(): void {
		$this->claimService = $this->createMock( ClaimService::class );
		$this->claimService->method( 'hasClaimable' )->willReturn( false );

		try {
			$this->executeSpecialPage( '', null, 'qqx' );
			$this->fail( 'An error page was expected.' );
		} catch ( ErrorPageError $e ) {
			$this->assertSame( 'requestimport-claim-error-none', $e->getMessageObject()->getKey() );
		}
	}

	/** @covers ::execute */
	public function testNameFormIsShown(): void {
		$html = $this->show( [], false, $this->newSession() );

		$this->assertStringContainsString( '(requestimport-claim-help)', $html );
		$this->assertStringContainsString( "name='wpusername'", $html );
	}

	/** @covers ::execute */
	public function testNameIsFilledInFromTheLink(): void {
		$request = new FauxRequest( [], false, $this->newSession() );
		[ $html ] = $this->executeSpecialPage( 'Alice', $request, 'qqx' );

		$this->assertStringContainsString( "value='Alice'", $html );
	}

	/** @covers ::execute */
	public function testNameThatCannotBeClaimedIsSaidAndAskedAgain(): void {
		$this->claimService->method( 'findClaim' )->willReturn(
			StatusValue::newFatal( 'requestimport-claim-error-unavailable' )
		);

		$html = $this->show( [ 'wpusername' => 'Nobody' ], true, $this->newSession() );

		$this->assertStringContainsString( '(requestimport-claim-error-unavailable)', $html );
		$this->assertStringContainsString( "name='wpusername'", $html );
		$this->assertStringContainsString( "value='Nobody'", $html );
	}

	/** @covers ::execute */
	public function testCodeIsShownBeforeTheEditIsMade(): void {
		$this->findsTarget( $this->newTarget() );
		$this->claimService->method( 'verify' )->willReturn(
			StatusValue::newFatal( 'requestimport-claim-token-no-token' )
		);

		$html = $this->show( [ 'wpusername' => 'Alice' ], true, $this->newSession() );

		$this->assertStringContainsString( '<code>abc123</code>', $html );
		$this->assertStringContainsString( '(requestimport-claim-token-help: ', $html );
		$this->assertStringNotContainsString( '(requestimport-claim-token-no-token)', $html );
		$this->assertStringNotContainsString( "name='wppassword'", $html );
	}

	/** @covers ::execute */
	public function testWhyTheEditDoesNotCountIsShownWhenCheckedAgain(): void {
		$this->findsTarget( $this->newTarget() );
		$this->claimService->method( 'verify' )->willReturn(
			StatusValue::newFatal( 'requestimport-claim-token-no-token' )
		);

		$html = $this->show(
			[ 'wpusername' => 'Alice', 'wpFormIdentifier' => 'token', 'wpEditToken' => '+\\' ],
			true,
			$this->newSession()
		);

		$this->assertStringContainsString( '(requestimport-claim-token-no-token)', $html );
		$this->assertStringContainsString( '<code>abc123</code>', $html );
	}

	/** @covers ::execute */
	public function testPasswordIsAskedForOnceTheEditIsFound(): void {
		$this->findsTarget( $this->newTarget() );
		$this->claimService->method( 'verify' )->willReturn( StatusValue::newGood() );
		$this->claimService->method( 'needsNewName' )->willReturn( false );

		$html = $this->show( [ 'wpusername' => 'Alice' ], true, $this->newSession() );

		$this->assertStringContainsString( "name='wppassword'", $html );
		$this->assertStringContainsString( "name='wpconfirmpassword'", $html );
		$this->assertStringContainsString( 'name="wpclaimtoken"', $html );
		$this->assertStringNotContainsString( "name='wpnewusername'", $html );
	}

	/** @covers ::execute */
	public function testNewNameIsAskedForWhenTheNameIsTaken(): void {
		$this->findsTarget( $this->newTarget() );
		$this->claimService->method( 'verify' )->willReturn( StatusValue::newGood() );
		$this->claimService->method( 'needsNewName' )->willReturn( true );

		$html = $this->show( [ 'wpusername' => 'Alice' ], true, $this->newSession() );

		$this->assertStringContainsString( "name='wpnewusername'", $html );
		$this->assertStringContainsString( '(requestimport-claim-form-newusername-help: Alice)', $html );
	}

	/** @covers ::execute */
	public function testRequestsAreLimited(): void {
		// A limit of one is used up by the first request, so that the second one is refused.
		$this->overrideConfigValue( MainConfigNames::RateLimits, [ 'requestimport-claim' => [ 'anon' => [ 1, 60 ] ] ] );
		$this->claimService->expects( $this->once() )->method( 'findClaim' )->willReturn(
			StatusValue::newFatal( 'requestimport-claim-error-unavailable' )
		);

		$session = $this->newSession();
		$this->show( [ 'wpusername' => 'Nobody' ], true, $session );
		$html = $this->show( [ 'wpusername' => 'Nobody' ], true, $session );

		$this->assertStringContainsString( '(requestimport-claim-error-limit)', $html );
	}

	/** @covers ::execute */
	public function testAccountIsTakenOver(): void {
		$target = $this->newTarget();
		$this->findsTarget( $target );
		$this->claimService->method( 'verify' )->willReturn( StatusValue::newGood() );
		$this->claimService->method( 'needsNewName' )->willReturn( false );
		$this->claimService->expects( $this->once() )
			->method( 'claim' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( $target, 'a long password', '' )
			->willReturn( StatusValue::newGood( 'Alice' ) );

		$session = $this->newSession();
		$html = $this->show( $this->newClaimData( $session, [] ), true, $session );

		$this->assertStringContainsString( '(requestimport-claim-success: Alice)', $html );
	}

	/** @covers ::execute */
	public function testNewNameIsPassedOn(): void {
		$target = $this->newTarget();
		$this->findsTarget( $target );
		$this->claimService->method( 'verify' )->willReturn( StatusValue::newGood() );
		$this->claimService->method( 'needsNewName' )->willReturn( true );
		$this->claimService->expects( $this->once() )
			->method( 'claim' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( $target, 'a long password', 'Alice 2' )
			->willReturn( StatusValue::newGood( 'Alice 2' ) );

		$session = $this->newSession();
		$html = $this->show( $this->newClaimData( $session, [ 'wpnewusername' => 'Alice 2' ] ), true, $session );

		$this->assertStringContainsString( '(requestimport-claim-success: Alice 2)', $html );
	}

	/** @covers ::execute */
	public function testRenameThatIsStillRunningIsSaid(): void {
		$target = $this->newTarget();
		$this->findsTarget( $target );
		$this->claimService->method( 'verify' )->willReturn( StatusValue::newGood() );
		$this->claimService->method( 'needsNewName' )->willReturn( true );
		$this->claimService->method( 'claim' )->willReturn( StatusValue::newGood( 'Alice 2' ) );
		$this->claimService->method( 'isRenaming' )->willReturn( true );

		$session = $this->newSession();
		$html = $this->show( $this->newClaimData( $session, [ 'wpnewusername' => 'Alice 2' ] ), true, $session );

		$this->assertStringContainsString( '(requestimport-claim-success-renaming: Alice 2)', $html );
	}

	/** @covers ::execute */
	public function testNothingIsDoneWithoutTheTokenOfTheVisit(): void {
		$this->findsTarget( $this->newTarget() );
		$this->claimService->method( 'verify' )->willReturn( StatusValue::newGood() );
		$this->claimService->method( 'needsNewName' )->willReturn( false );
		$this->claimService->expects( $this->never() )->method( 'claim' );

		$session = $this->newSession();
		$html = $this->show( $this->newClaimData( $session, [ 'wpclaimtoken' => 'not the token' ] ), true, $session );

		$this->assertStringContainsString( '(sessionfailure)', $html );
		$this->assertStringNotContainsString( '(requestimport-claim-success', $html );
	}

	/** @covers ::execute */
	public function testNothingIsDoneWhenThePasswordsDiffer(): void {
		$this->findsTarget( $this->newTarget() );
		$this->claimService->method( 'verify' )->willReturn( StatusValue::newGood() );
		$this->claimService->method( 'needsNewName' )->willReturn( false );
		$this->claimService->expects( $this->never() )->method( 'claim' );

		$session = $this->newSession();
		$html = $this->show(
			$this->newClaimData( $session, [ 'wpconfirmpassword' => 'another password' ] ),
			true,
			$session
		);

		$this->assertStringContainsString( '(requestimport-claim-error-password-mismatch)', $html );
	}

	/** @covers ::execute */
	public function testNothingIsDoneWhenTheEditIsNoLongerFound(): void {
		$this->findsTarget( $this->newTarget() );
		$this->claimService->method( 'verify' )->willReturn(
			StatusValue::newFatal( 'requestimport-claim-token-no-recent-edit' )
		);
		$this->claimService->expects( $this->never() )->method( 'claim' );

		$session = $this->newSession();
		$html = $this->show( $this->newClaimData( $session, [] ), true, $session );

		$this->assertStringContainsString( '<code>abc123</code>', $html );
		$this->assertStringNotContainsString( '(requestimport-claim-success', $html );
	}

	/** @covers ::execute */
	public function testFailureOfTheClaimIsShown(): void {
		$this->findsTarget( $this->newTarget() );
		$this->claimService->method( 'verify' )->willReturn( StatusValue::newGood() );
		$this->claimService->method( 'needsNewName' )->willReturn( false );
		$this->claimService->method( 'claim' )->willReturn(
			StatusValue::newFatal( 'requestimport-claim-error-failed' )
		);

		$session = $this->newSession();
		$html = $this->show( $this->newClaimData( $session, [] ), true, $session );

		$this->assertStringContainsString( '(requestimport-claim-error-failed)', $html );
		$this->assertStringNotContainsString( '(requestimport-claim-success', $html );
	}

	/** @covers ::isListed */
	public function testListedOnlyWhileThereIsSomethingToClaim(): void {
		$this->assertTrue( $this->newSpecialPage()->isListed() );

		$this->claimService = $this->createMock( ClaimService::class );
		$this->claimService->method( 'hasClaimable' )->willReturn( false );
		$this->assertFalse( $this->newSpecialPage()->isListed() );
	}

	/** @covers ::doesWrites */
	public function testDoesWrites(): void {
		$this->assertTrue( $this->newSpecialPage()->doesWrites() );
	}
}
