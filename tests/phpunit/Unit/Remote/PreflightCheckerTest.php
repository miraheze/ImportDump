<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Remote\PreflightChecker;
use Miraheze\RequestImport\Remote\PreflightProblem;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\PreflightResult;
use Miraheze\RequestImport\Remote\RemoteCredentials;
use Miraheze\RequestImport\Remote\RemoteRightsChecker;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use Miraheze\RequestImport\Remote\RemoteWikiInfo;
use Miraheze\RequestImport\Requirements\TargetState;
use Miraheze\RequestImport\Requirements\TargetStateProvider;
use function array_map;

/**
 * @covers \Miraheze\RequestImport\Remote\PreflightChecker
 * @covers \Miraheze\RequestImport\Remote\PreflightResult
 */
class PreflightCheckerTest extends MediaWikiUnitTestCase {

	private function newInfo(
		string $rightsUrl,
		string $rightsText,
		int $pages,
		int $revisions,
		int $files
	): RemoteWikiInfo {
		return new RemoteWikiInfo(
			'https://example.org/w/api.php', 'Example', 'MediaWiki 1.43.0', 'en',
			$rightsText, $rightsUrl, $pages, $revisions, $files, [], []
		);
	}

	private const array MAP = [
		'https://creativecommons.org/licenses/by-sa/4.0/' => [
			'https://creativecommons.org/licenses/by-sa/3.0/',
			'https://creativecommons.org/publicdomain/',
		],
		'https://creativecommons.org/licenses/by-sa/3.0/' => [
			'https://creativecommons.org/publicdomain/',
		],
	];

	private const string TARGET = 'https://creativecommons.org/licenses/by-sa/4.0/';

	/**
	 * @param RemoteWikiInfo|RemoteWikiException $answer
	 * @param array<string, list<string>> $map
	 * @param ?string $targetLicense What the target wiki reports, or null if it reports nothing.
	 * @param ?list<string> $groups The groups of the requester on the target wiki, or null without an account.
	 */
	private function newChecker(
		RemoteWikiInfo|RemoteWikiException $answer,
		array $map,
		?string $targetLicense,
		?array $groups
	): PreflightChecker {
		$client = $this->createMock( RemoteWikiClient::class );
		if ( $answer instanceof RemoteWikiException ) {
			$client->method( 'connect' )->willThrowException( $answer );
		} else {
			$client->method( 'connect' )->willReturn( $answer );
		}

		$state = new TargetState(
			null,
			$targetLicense !== null ? [ TargetState::LICENSE_SETTING => [ $targetLicense ] ] : [],
			[]
		);

		$provider = $this->createMock( TargetStateProvider::class );
		$provider->method( 'getGroups' )->willReturn( $groups );
		$provider->method( 'getState' )->willReturn( $state );

		return new PreflightChecker(
			$this->createMock( RemoteRightsChecker::class ),
			$client,
			new ServiceOptions( PreflightChecker::CONSTRUCTOR_OPTIONS, [
				ConfigNames::LicenseCompatibility => $map,
				ConfigNames::RemoteMaxFiles => 100,
				ConfigNames::RemoteMaxPages => 1000,
				ConfigNames::RemoteMaxRevisions => 5000,
				MainConfigNames::LocalDatabases => [ 'targetwiki' ],
			] ),
			$provider
		);
	}

	private function check(
		RemoteWikiInfo|RemoteWikiException $answer,
		string $targetLicense
	): PreflightResult {
		return $this->newChecker( $answer, self::MAP, $targetLicense, [] )
			->check( ' https://example.org ', 'targetwiki', 'Requester', null );
	}

	public function testWikiThatFitsIsAccepted(): void {
		$info = $this->newInfo( 'https://creativecommons.org/licenses/by-sa/4.0/', 'CC BY-SA 4.0', 1000, 5000, 100 );

		$result = $this->check( $info, self::TARGET );

		$this->assertTrue( $result->isOK() );
		$this->assertSame( $info, $result->info );
		$this->assertSame( [], $result->problems );
	}

	/** @dataProvider provideCompatibleLicenses */
	public function testLicenseThatCanBeImportedIntoTheTarget( string $source, string $target ): void {
		$result = $this->check( $this->newInfo( $source, 'License', 1, 1, 0 ), $target );

		$this->assertSame( [], $result->problems );
	}

	/** @dataProvider provideLicenseNames */
	public function testLicenseIsReadFromItsNameWhenTheAddressIsNotOne( string $name, bool $allowed ): void {
		$info = $this->newInfo( 'https://www.fandom.com/licensing', $name, 1, 1, 0 );

		$result = $this->check( $info, self::TARGET );

		$this->assertSame( $allowed, $result->problems === [] );
	}

	public static function provideLicenseNames(): array {
		return [
			'without a version' => [ 'CC-BY-SA', true ],
			'with a version' => [ 'CC BY-SA 4.0', true ],
			'older version' => [ 'cc-by-sa 3.0', true ],
			'full name' => [ 'Creative Commons Attribution-ShareAlike 4.0 International (CC BY-SA 4.0)', true ],
			'full name without the short one' => [ 'Creative Commons Attribution-ShareAlike 4.0 International', true ],
			'full name of an older version' => [ 'Creative Commons Attribution-ShareAlike 3.0 Unported', true ],
			'full name, attribution only' => [ 'Creative Commons Attribution 4.0 International', false ],
			'non commercial' => [ 'Creative Commons Attribution-NonCommercial-ShareAlike 3.0', false ],
			'short non commercial' => [ 'CC BY-NC-SA 3.0', false ],
			'attribution only' => [ 'CC-BY 4.0', false ],
			'another license' => [ 'All rights reserved', false ],
		];
	}

	public static function provideCompatibleLicenses(): array {
		return [
			'same license' => [ self::TARGET, self::TARGET ],
			'same license, other writing' => [ 'HTTP://WWW.CreativeCommons.org/licenses/by-sa/4.0', self::TARGET ],
			'a page of the same license' => [
				'https://creativecommons.org/licenses/by-sa/4.0/legalcode',
				self::TARGET,
			],
			'older version of a license' => [ 'http://creativecommons.org/licenses/by-sa/3.0/', self::TARGET ],
			'scheme relative' => [ '//creativecommons.org/licenses/by-sa/3.0/deed.en', self::TARGET ],
			'public domain' => [ 'https://creativecommons.org/publicdomain/zero/1.0/', self::TARGET ],
			'public domain into the older license' => [
				'https://creativecommons.org/publicdomain/zero/1.0/',
				'https://creativecommons.org/licenses/by-sa/3.0/',
			],
			'a target that continues the key' => [
				'https://creativecommons.org/licenses/by-sa/3.0/',
				'https://creativecommons.org/licenses/by-sa/4.0/legalcode',
			],
		];
	}

	/** @dataProvider provideIncompatibleLicenses */
	public function testLicenseThatCannotBeImportedIntoTheTarget( string $source, string $target ): void {
		$result = $this->check( $this->newInfo( $source, 'License', 1, 1, 0 ), $target );

		$this->assertCount( 1, $result->problems );
		$this->assertSame( PreflightProblemKind::LicenseNotAllowed, $result->problems[0]->kind );
		$this->assertSame( [ $source, $target ], $result->problems[0]->params );
	}

	public static function provideIncompatibleLicenses(): array {
		return [
			'newer version into the older license' => [
				'https://creativecommons.org/licenses/by-sa/4.0/',
				'https://creativecommons.org/licenses/by-sa/3.0/',
			],
			'unlisted license' => [ 'https://example.com/our-terms', self::TARGET ],
			'longer version number' => [ 'https://creativecommons.org/licenses/by-sa/3.01/', self::TARGET ],
			'target that is not listed accepts only itself' => [
				'https://creativecommons.org/publicdomain/zero/1.0/',
				'https://example.com/terms',
			],
		];
	}

	public function testLicenseWithOnlyANameIsRefused(): void {
		$result = $this->check( $this->newInfo( '', 'Our own terms', 1, 1, 1 ), self::TARGET );

		$this->assertSame( PreflightProblemKind::LicenseNotAllowed, $result->problems[0]->kind );
		$this->assertSame( [ 'Our own terms', self::TARGET ], $result->problems[0]->params );
	}

	public function testMissingLicenseIsRefused(): void {
		$result = $this->check( $this->newInfo( '', '', 1, 1, 1 ), self::TARGET );

		$this->assertCount( 1, $result->problems );
		$this->assertSame( PreflightProblemKind::LicenseMissing, $result->problems[0]->kind );
	}

	public function testTargetThatReportsNoLicenseCannotBeCompared(): void {
		$checker = $this->newChecker( $this->newInfo( self::TARGET, 'CC', 1, 1, 1 ), self::MAP, null, [] );

		$result = $checker->check( 'https://example.org', 'targetwiki', 'Requester', null );

		$this->assertCount( 1, $result->problems );
		$this->assertSame( PreflightProblemKind::TargetLicenseUnknown, $result->problems[0]->kind );
	}

	public function testEmptyMapAllowsOnlyTheSameLicense(): void {
		$checker = $this->newChecker(
			$this->newInfo( 'https://creativecommons.org/licenses/by-sa/3.0/', 'CC', 1, 1, 1 ),
			[],
			self::TARGET,
			[]
		);

		$result = $checker->check( 'https://example.org', 'targetwiki', 'Requester', null );

		$this->assertSame( PreflightProblemKind::LicenseNotAllowed, $result->problems[0]->kind );
	}

	public function testEmptyEntryOfTheMapAllowsNothing(): void {
		$checker = $this->newChecker(
			$this->newInfo( 'https://example.com/our-terms', 'Our terms', 1, 1, 1 ),
			[ self::TARGET => [ '' ] ],
			self::TARGET,
			[]
		);

		$result = $checker->check( 'https://example.org', 'targetwiki', 'Requester', null );

		$this->assertSame( PreflightProblemKind::LicenseNotAllowed, $result->problems[0]->kind );
	}

	public function testWikiThatIsTooBigHasAProblemForEachLimit(): void {
		$info = $this->newInfo( self::TARGET, 'CC BY-SA', 1001, 5001, 101 );

		$result = $this->check( $info, self::TARGET );

		$this->assertFalse( $result->isOK() );
		$this->assertSame( $info, $result->info );
		$this->assertSame(
			[
				[ PreflightProblemKind::TooManyPages, [ 1001, 1000 ] ],
				[ PreflightProblemKind::TooManyRevisions, [ 5001, 5000 ] ],
				[ PreflightProblemKind::TooManyFiles, [ 101, 100 ] ],
			],
			array_map(
				static fn ( PreflightProblem $problem ): array => [ $problem->kind, $problem->params ],
				$result->problems
			)
		);
	}

	public function testWikiThatCannotBeReadHasOneProblemAndNoInfo(): void {
		$answer = new RemoteWikiException( PreflightProblemKind::PrivateWiki, 'Login needed' );

		$result = $this->check( $answer, self::TARGET );

		$this->assertFalse( $result->isOK() );
		$this->assertNull( $result->info );
		$this->assertCount( 1, $result->problems );
		$this->assertSame( PreflightProblemKind::PrivateWiki, $result->problems[0]->kind );
		$this->assertSame( [], $result->problems[0]->params );
	}

	public function testTargetThatDoesNotExistIsRefusedBeforeAnythingIsFetched(): void {
		$client = $this->createMock( RemoteWikiClient::class );
		$client->expects( $this->never() )->method( 'connect' );

		$checker = new PreflightChecker(
			$this->createMock( RemoteRightsChecker::class ),
			$client,
			new ServiceOptions( PreflightChecker::CONSTRUCTOR_OPTIONS, [
				ConfigNames::LicenseCompatibility => self::MAP,
				ConfigNames::RemoteMaxFiles => 100,
				ConfigNames::RemoteMaxPages => 1000,
				ConfigNames::RemoteMaxRevisions => 5000,
				MainConfigNames::LocalDatabases => [ 'targetwiki' ],
			] ),
			$this->createMock( TargetStateProvider::class )
		);

		$result = $checker->check( 'https://example.org', 'otherwiki', 'Requester', null );

		$this->assertNull( $result->info );
		$this->assertSame( PreflightProblemKind::InvalidTarget, $result->problems[0]->kind );
	}

	public function testRequesterWithoutAnAccountOnTheTargetIsRefused(): void {
		$checker = $this->newChecker( $this->newInfo( self::TARGET, 'CC', 1, 1, 1 ), self::MAP, self::TARGET, null );

		$result = $checker->check( 'https://example.org', 'targetwiki', 'Requester', null );

		$this->assertNull( $result->info );
		$this->assertSame( PreflightProblemKind::InvalidTarget, $result->problems[0]->kind );
	}

	public function testLoginIsPassedToTheWiki(): void {
		$credentials = new RemoteCredentials( 'Name@Import', 'hunter2' );
		$client = $this->createMock( RemoteWikiClient::class );
		$client->expects( $this->once() )
			->method( 'connect' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( 'https://example.org', $credentials )
			->willThrowException( new RemoteWikiException( PreflightProblemKind::LoginFailed, 'refused' ) );

		$provider = $this->createMock( TargetStateProvider::class );
		$provider->method( 'getGroups' )->willReturn( [] );

		$checker = new PreflightChecker(
			$this->createMock( RemoteRightsChecker::class ),
			$client,
			new ServiceOptions( PreflightChecker::CONSTRUCTOR_OPTIONS, [
				ConfigNames::LicenseCompatibility => self::MAP,
				ConfigNames::RemoteMaxFiles => 100,
				ConfigNames::RemoteMaxPages => 1000,
				ConfigNames::RemoteMaxRevisions => 5000,
				MainConfigNames::LocalDatabases => [ 'targetwiki' ],
			] ),
			$provider
		);

		$result = $checker->check( 'https://example.org', 'targetwiki', 'Requester', $credentials );

		$this->assertSame( PreflightProblemKind::LoginFailed, $result->problems[0]->kind );
	}
}
