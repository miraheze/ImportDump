<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Api;

use MediaWiki\Api\ApiUsageException;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\Api\ApiTestCase;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use Miraheze\RequestImport\Tests\Unit\Remote\FakeRemoteFetcher;
use function json_encode;

/**
 * @group API
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Api\ApiRequestImportPreflight
 */
class ApiRequestImportPreflightTest extends ApiTestCase {

	private const string TARGET_LICENSE = 'https://creativecommons.org/licenses/by-sa/4.0/';

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			ConfigNames::LicenseCompatibility => [
				self::TARGET_LICENSE => [ 'https://creativecommons.org/licenses/by-sa/3.0/' ],
			],
			MainConfigNames::LocalDatabases => [ WikiMap::getCurrentWikiId() ],
		] );

		$this->setTemporaryHook(
			'RequestImportGetTargetState',
			/**
			 * @param string $target @phan-unused-param
			 * @param string[] $groups @phan-unused-param
			 */
			static function (
				string $target,
				array $groups,
				?array &$extensions,
				array &$settings,
				array &$rights
			): void {
				$settings['license'] = [ self::TARGET_LICENSE ];
			}
		);
	}

	private function siteInfo( string $license ): string {
		return json_encode( [
			'query' => [
				'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
				'rightsinfo' => [ 'url' => $license, 'text' => 'License' ],
				'statistics' => [ 'pages' => 12, 'edits' => 340, 'images' => 5 ],
			],
		] );
	}

	/** @param array<string, string|RemoteWikiException> $responses */
	private function useFetcher( array $responses ): void {
		$this->setService( 'RequestImport.RemoteFetcher', new FakeRemoteFetcher( $responses ) );
	}

	/** @return array<string, mixed> */
	private function preflight( string $url, string $target ): array {
		[ $result ] = $this->doApiRequestWithToken(
			[ 'action' => 'requestimportpreflight', 'url' => $url, 'target' => $target ],
			null,
			$this->getTestUser()->getAuthority()
		);

		return $result['requestimportpreflight'];
	}

	public function testWikiThatCanBeImported(): void {
		$this->useFetcher( [
			'https://example.org/w/api.php?' => $this->siteInfo( 'https://creativecommons.org/licenses/by-sa/3.0/' ),
		] );

		$result = $this->preflight( 'https://example.org/w/api.php', WikiMap::getCurrentWikiId() );

		$this->assertTrue( $result['ok'] );
		$this->assertSame( [], $result['problems'] );
		$this->assertSame(
			[
				'apiurl' => 'https://example.org/w/api.php',
				'sitename' => 'Example',
				'generator' => 'MediaWiki 1.43.0',
				'language' => 'en',
				'license' => [ 'text' => 'License', 'url' => 'https://creativecommons.org/licenses/by-sa/3.0/' ],
				'pages' => 12,
				'revisions' => 340,
				'files' => 5,
			],
			$result['wiki']
		);
	}

	public function testWikiWithAProblemIsReportedWithAMessage(): void {
		$this->useFetcher( [ 'https://example.org/w/api.php?' => $this->siteInfo( 'https://example.com/terms' ) ] );

		$result = $this->preflight( 'https://example.org/w/api.php', WikiMap::getCurrentWikiId() );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( PreflightProblemKind::LicenseNotAllowed->value, $result['problems'][0]['kind'] );
		$this->assertStringContainsString( 'https://example.com/terms', $result['problems'][0]['message'] );
		$this->assertStringContainsString( self::TARGET_LICENSE, $result['problems'][0]['message'] );
		$this->assertSame( 'Example', $result['wiki']['sitename'] );
	}

	public function testWikiThatCannotBeReadHasNoInfo(): void {
		$this->useFetcher( [] );

		$result = $this->preflight( 'https://example.org/w/api.php', WikiMap::getCurrentWikiId() );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( PreflightProblemKind::Unreachable->value, $result['problems'][0]['kind'] );
		$this->assertArrayNotHasKey( 'wiki', $result );
	}

	public function testTargetThatDoesNotExistIsReported(): void {
		$this->useFetcher( [] );

		$result = $this->preflight( 'https://example.org/w/api.php', 'missingwiki' );

		$this->assertFalse( $result['ok'] );
		$this->assertSame( PreflightProblemKind::InvalidTarget->value, $result['problems'][0]['kind'] );
		$this->assertArrayNotHasKey( 'wiki', $result );
	}

	public function testRightToRequestImportsIsNeeded(): void {
		$this->useFetcher( [] );
		$this->setGroupPermissions( 'user', 'request-import', false );

		$this->expectException( ApiUsageException::class );
		$this->doApiRequestWithToken(
			[
				'action' => 'requestimportpreflight',
				'url' => 'https://example.org/w/api.php',
				'target' => WikiMap::getCurrentWikiId(),
			],
			null,
			$this->getTestUser()->getAuthority()
		);
	}

	public function testLoginIsUsedToReadAPrivateWiki(): void {
		$fetcher = new FakeRemoteFetcher( [
			'https://example.org/w/api.php?action=query&format=json&formatversion=2&meta=tokens&type=login' =>
				json_encode( [ 'query' => [ 'tokens' => [ 'logintoken' => 'abc' ] ] ] ),
			'POST https://example.org/w/api.php' => json_encode( [ 'login' => [ 'result' => 'Success' ] ] ),
			'https://example.org/w/api.php?' => $this->siteInfo( 'https://creativecommons.org/licenses/by-sa/3.0/' ),
		] );
		$this->setService( 'RequestImport.RemoteFetcher', $fetcher );

		[ $result ] = $this->doApiRequestWithToken(
			[
				'action' => 'requestimportpreflight',
				'url' => 'https://example.org/w/api.php',
				'target' => WikiMap::getCurrentWikiId(),
				'username' => 'Name@Import',
				'password' => 'hunter2',
			],
			null,
			$this->getTestUser()->getAuthority()
		);

		$this->assertTrue( $result['requestimportpreflight']['ok'] );
		$this->assertSame( 'hunter2', $fetcher->posted[0]['fields']['lgpassword'] );
		$this->assertStringNotContainsString( 'hunter2', json_encode( $result ) );
	}

	public function testRefusedLoginIsReported(): void {
		$this->useFetcher( [
			'https://example.org/w/api.php?action=query' =>
				json_encode( [ 'query' => [ 'tokens' => [ 'logintoken' => 'abc' ] ] ] ),
			'POST https://example.org/w/api.php' => json_encode( [ 'login' => [ 'result' => 'Failed' ] ] ),
		] );

		[ $result ] = $this->doApiRequestWithToken(
			[
				'action' => 'requestimportpreflight',
				'url' => 'https://example.org/w/api.php',
				'target' => WikiMap::getCurrentWikiId(),
				'username' => 'Name@Import',
				'password' => 'wrong',
			],
			null,
			$this->getTestUser()->getAuthority()
		);

		$this->assertFalse( $result['requestimportpreflight']['ok'] );
		$this->assertSame(
			PreflightProblemKind::LoginFailed->value,
			$result['requestimportpreflight']['problems'][0]['kind']
		);
	}
}
