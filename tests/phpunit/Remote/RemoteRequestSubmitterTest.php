<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWiki\Status\Status;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Remote\CredentialCipher;
use Miraheze\RequestImport\Remote\RemoteCredentials;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteRequestSubmitter;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use Miraheze\RequestImport\Tests\Unit\Remote\FakeRemoteFetcher;
use function json_encode;
use function str_repeat;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteRequestSubmitter
 */
class RemoteRequestSubmitterTest extends MediaWikiIntegrationTestCase {

	private const string TARGET_LICENSE = 'https://creativecommons.org/licenses/by-sa/4.0/';

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValues( [
			ConfigNames::EnableRemoteImports => true,
			ConfigNames::LicenseCompatibility => [ self::TARGET_LICENSE => [] ],
			ConfigNames::RemoteOptions => [ 'deleted' => true, 'logs' => false, 'protections' => true ],
			MainConfigNames::LocalDatabases => [ WikiMap::getCurrentWikiId() ],
			MainConfigNames::VirtualDomainsMapping => [
				'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
			],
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

	private function useWiki( string $license ): void {
		$this->setService( 'RequestImport.RemoteFetcher', new FakeRemoteFetcher( [
			'https://example.org/w/api.php?action=query&format=json&formatversion=2&meta=tokens&type=login' =>
				json_encode( [ 'query' => [ 'tokens' => [ 'logintoken' => 'abc' ] ] ] ),
			'POST https://example.org/w/api.php' => json_encode( [ 'login' => [ 'result' => 'Success' ] ] ),
			'https://example.org/w/api.php?' => json_encode( [
				'query' => [
					'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
					'rightsinfo' => [ 'url' => $license, 'text' => 'License' ],
					'statistics' => [ 'pages' => 12, 'edits' => 340, 'images' => 5 ],
				],
			] ),
		] ) );
	}

	private function newCipher( string $secret ): CredentialCipher {
		return new CredentialCipher( new ServiceOptions(
			CredentialCipher::CONSTRUCTOR_OPTIONS,
			[ ConfigNames::RemoteCredentialSecret => $secret ]
		) );
	}

	private function getSubmitter(): RemoteRequestSubmitter {
		$submitter = $this->getServiceContainer()->getService( 'RequestImport.RemoteRequestSubmitter' );
		'@phan-var RemoteRequestSubmitter $submitter';
		return $submitter;
	}

	private function submit( RemoteImportOptions $requested ): Status {
		return $this->getSubmitter()->submit(
			$this->getTestUser()->getUser(),
			'https://example.org/w/api.php',
			WikiMap::getCurrentWikiId(),
			'A reason',
			$requested,
			null
		);
	}

	public function testRequestIsMadeWithTheWikiAndOnlyTheAllowedOptions(): void {
		$this->useWiki( self::TARGET_LICENSE );

		$status = $this->submit( RemoteImportOptions::fromArray( [
			'deleted' => true,
			'logs' => true,
			'protections' => false,
		] ) );

		$this->assertStatusGood( $status );
		$id = $status->getValue();

		$manager = $this->getServiceContainer()->getService( 'RequestImport.RequestManager' );
		'@phan-var \Miraheze\RequestImport\Request\RequestManager $manager';
		$manager->loadFromID( $id );

		$this->assertSame( RequestType::Remote, $manager->getType() );
		$this->assertSame( RequestStatus::Pending, $manager->getStatus() );
		$this->assertSame( 'A reason', $manager->getReason() );
		$this->assertSame( 'https://example.org/w/api.php', $manager->getSource() );

		$remote = $manager->getRemoteRequest();
		$this->assertNotNull( $remote );
		$this->assertSame( 'Example', $remote->siteName );
		$this->assertSame( 340, $remote->revisions );
		$this->assertSame( [ 'deleted' ], $remote->options->getEnabled() );
	}

	public function testNothingIsMadeWhileItIsDisabled(): void {
		$this->overrideConfigValue( ConfigNames::EnableRemoteImports, false );
		$this->useWiki( self::TARGET_LICENSE );

		$status = $this->submit( RemoteImportOptions::none() );

		$this->assertStatusError( 'requestimport-remote-disabled', $status );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testWikiThatCannotBeImportedMakesNoRequest(): void {
		$this->useWiki( 'https://example.com/our-terms' );

		$status = $this->submit( RemoteImportOptions::none() );

		$this->assertStatusError( 'requestimport-preflight-license-not-allowed', $status );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testWikiWithAnApiAddressThatIsTooLongMakesNoRequest(): void {
		$this->setService( 'RequestImport.RemoteFetcher', new FakeRemoteFetcher( [
			'https://example.org/' => json_encode( [
				'query' => [
					'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
					'rightsinfo' => [ 'url' => self::TARGET_LICENSE, 'text' => 'License' ],
				],
			] ),
		] ) );

		$status = $this->getSubmitter()->submit(
			$this->getTestUser()->getUser(),
			'https://example.org/' . str_repeat( 'a', 300 ) . '/api.php',
			WikiMap::getCurrentWikiId(),
			'A reason',
			RemoteImportOptions::none(),
			null
		);

		$this->assertStatusError( 'requestimport-preflight-invalid-url', $status );
		$this->assertSame( 0, $this->countRequests() );
	}

	private function submitWithLogin( RemoteCredentials $credentials ): Status {
		return $this->getSubmitter()->submit(
			$this->getTestUser()->getUser(),
			'https://example.org/w/api.php',
			WikiMap::getCurrentWikiId(),
			'A reason',
			RemoteImportOptions::none(),
			$credentials
		);
	}

	public function testLoginIsKeptEncryptedForTheRequest(): void {
		$this->useWiki( self::TARGET_LICENSE );
		$this->setService( 'RequestImport.CredentialCipher', $this->newCipher( 'a long and random secret' ) );

		$status = $this->submitWithLogin( new RemoteCredentials( 'Name@Import', 'hunter2' ) );
		$this->assertStatusGood( $status );

		$requestId = (int)$status->getValue();
		$stored = $this->getDb()->newSelectQueryBuilder()
			->select( 'credential_secret' )
			->from( 'import_request_credentials' )
			->where( [ 'request_id' => $requestId ] )
			->caller( __METHOD__ )
			->fetchField();

		$this->assertNotSame( 'hunter2', $stored );
		$this->assertStringNotContainsString( 'hunter2', (string)$stored );

		$store = $this->getServiceContainer()->getService( 'RequestImport.RemoteCredentialStore' );
		'@phan-var \Miraheze\RequestImport\Remote\RemoteCredentialStore $store';
		$this->assertSame( 'Name@Import', $store->getUsername( $requestId ) );
		$this->assertSame( 'hunter2', $store->get( $requestId )?->password );
	}

	public function testLoginIsRefusedWithoutASecret(): void {
		$this->useWiki( self::TARGET_LICENSE );
		$this->setService( 'RequestImport.CredentialCipher', $this->newCipher( '' ) );

		$status = $this->submitWithLogin( new RemoteCredentials( 'Name@Import', 'hunter2' ) );

		$this->assertStatusError( 'requestimport-remote-credentials-unavailable', $status );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testLoginThatIsTooLongIsRefused(): void {
		$this->useWiki( self::TARGET_LICENSE );
		$this->setService( 'RequestImport.CredentialCipher', $this->newCipher( 'a long and random secret' ) );

		$status = $this->submitWithLogin( new RemoteCredentials( 'Name@Import', str_repeat( 'a', 256 ) ) );

		$this->assertStatusError( 'requestimport-remote-credentials-too-long', $status );
		$this->assertSame( 0, $this->countRequests() );
	}

	public function testLoginIsRemovedWhenTheRequestIsComplete(): void {
		$this->useWiki( self::TARGET_LICENSE );
		$this->setService( 'RequestImport.CredentialCipher', $this->newCipher( 'a long and random secret' ) );

		$requestId = (int)$this->submitWithLogin( new RemoteCredentials( 'Name@Import', 'hunter2' ) )->getValue();

		$manager = $this->getServiceContainer()->getService( 'RequestImport.RequestManager' );
		'@phan-var \Miraheze\RequestImport\Request\RequestManager $manager';
		$manager->loadFromID( $requestId );
		$this->assertSame( 'Name@Import', $manager->getRemoteLoginName() );

		$manager->setStatus( RequestStatus::Failed );
		$this->assertSame( 'Name@Import', $manager->getRemoteLoginName() );

		$manager->setStatus( RequestStatus::Declined );
		$this->assertNull( $manager->getRemoteLoginName() );
	}

	private function countRequests(): int {
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'import_requests' )
			->caller( __METHOD__ )
			->fetchField();
	}
}
