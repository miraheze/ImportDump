<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\Authority;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\RemotePageRights;
use Miraheze\RequestImport\Remote\RemoteRevisionWriter;
use Miraheze\RequestImport\Remote\RemoteUserResolver;
use const NS_HELP;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteRevisionWriter
 * @covers \Miraheze\RequestImport\Remote\RemotePageRights
 */
class RemoteRevisionWriterTest extends MediaWikiIntegrationTestCase {

	use MockAuthorityTrait;

	private function newWriter( ?Authority $requester ): RemoteRevisionWriter {
		$services = $this->getServiceContainer();
		$pageRights = $services->getService( 'RequestImport.RemotePageRights' );
		'@phan-var RemotePageRights $pageRights';

		$writer = new RemoteRevisionWriter(
			$services->getChangeTagsStore(),
			$services->getConnectionProvider(),
			$services->getContentHandlerFactory(),
			$pageRights,
			new RemoteUserResolver( $services->getUserFactory() ),
			$services->getRevisionStore(),
			new ServiceOptions( RemoteRevisionWriter::CONSTRUCTOR_OPTIONS, $services->getMainConfig() ),
			$services->getSlotRoleRegistry(),
			$services->getWikiPageFactory()
		);

		$writer->setRequester( $requester );
		return $writer;
	}

	private function newTitle( string $text ): Title {
		$title = Title::newFromText( $text );
		$this->assertNotNull( $title );
		return $title;
	}

	public function testNothingIsHeldBackWithoutARequester(): void {
		$writer = $this->newWriter( null );

		$this->assertTrue( $writer->mayWrite( $this->newTitle( 'MediaWiki:Common.js' ) ) );
		$this->assertTrue( $writer->mayWrite( $this->newTitle( 'User:Example/common.js' ) ) );
	}

	public function testPagesOfScriptsAndInterfaceNeedTheirRights(): void {
		$writer = $this->newWriter( $this->mockAnonNullAuthority() );

		$this->assertTrue( $writer->mayWrite( $this->newTitle( 'Some page' ) ) );
		$this->assertTrue( $writer->mayWrite( $this->newTitle( 'User:Example/notes' ) ) );

		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'MediaWiki:Sidebar' ) ) );
		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'MediaWiki:Common.js' ) ) );
		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'MediaWiki:Common.css' ) ) );
		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'MediaWiki:Foo.json' ) ) );
		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'User:Example/common.js' ) ) );
		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'User:Example/common.css' ) ) );
		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'User:Example/data.json' ) ) );
	}

	public function testHavingOnlySomeOfTheRightsIsNotEnough(): void {
		$writer = $this->newWriter( $this->mockAnonAuthorityWithPermissions( [ 'editinterface' ] ) );

		$this->assertTrue( $writer->mayWrite( $this->newTitle( 'MediaWiki:Sidebar' ) ) );
		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'MediaWiki:Common.js' ) ) );
	}

	public function testPagesAreWrittenWithAllOfTheRightsTheyNeed(): void {
		$writer = $this->newWriter( $this->mockAnonAuthorityWithPermissions( [ 'editinterface', 'editsitejs' ] ) );

		$this->assertTrue( $writer->mayWrite( $this->newTitle( 'MediaWiki:Common.js' ) ) );
		$this->assertFalse( $writer->mayWrite( $this->newTitle( 'User:Example/common.js' ) ) );
	}

	public function testNamespacesThatAreProtectedNeedTheRightThatProtectsThem(): void {
		$this->overrideConfigValue( MainConfigNames::NamespaceProtection, [ NS_HELP => [ 'gadgets-edit' ] ] );

		$denied = $this->newWriter( $this->mockAnonNullAuthority() );
		$this->assertFalse( $denied->mayWrite( $this->newTitle( 'Help:Page' ) ) );
		$this->assertTrue( $denied->mayWrite( $this->newTitle( 'Page' ) ) );

		$allowed = $this->newWriter( $this->mockAnonAuthorityWithPermissions( [ 'gadgets-edit' ] ) );
		$this->assertTrue( $allowed->mayWrite( $this->newTitle( 'Help:Page' ) ) );
	}
}
