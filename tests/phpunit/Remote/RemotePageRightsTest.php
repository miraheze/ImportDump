<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\RemotePageRights;
use function array_unique;
use function array_values;
use const NS_HELP;

/**
 * @group RequestImport
 * @covers \Miraheze\RequestImport\Remote\RemotePageRights
 */
class RemotePageRightsTest extends MediaWikiIntegrationTestCase {

	private function newRights(): RemotePageRights {
		$rights = $this->getServiceContainer()->getService( 'RequestImport.RemotePageRights' );
		'@phan-var RemotePageRights $rights';
		return $rights;
	}

	private function getRights( string $text ): array {
		$title = Title::newFromText( $text );
		$this->assertNotNull( $title );
		return $this->newRights()->getRequiredRights( $title );
	}

	public function testPagesOfTheInterfaceAndOfScriptsNeedTheirRights(): void {
		$this->assertSame( [], $this->getRights( 'Some page' ) );
		$this->assertSame( [], $this->getRights( 'User:Example/notes' ) );
		$this->assertContains( 'editinterface', $this->getRights( 'MediaWiki:Sidebar' ) );
		$this->assertContains( 'editsitejs', $this->getRights( 'MediaWiki:Common.js' ) );
		$this->assertContains( 'editsitecss', $this->getRights( 'MediaWiki:Common.css' ) );
		$this->assertContains( 'editsitejson', $this->getRights( 'MediaWiki:Foo.json' ) );
		$this->assertSame( [ 'edituserjs' ], $this->getRights( 'User:Example/common.js' ) );
		$this->assertSame( [ 'editusercss' ], $this->getRights( 'User:Example/common.css' ) );
		$this->assertSame( [ 'edituserjson' ], $this->getRights( 'User:Example/data.json' ) );
	}

	public function testRightsAreNotRepeated(): void {
		$rights = $this->getRights( 'MediaWiki:Common.js' );

		$this->assertSame( array_values( array_unique( $rights ) ), $rights );
	}

	public function testProtectedNamespaceNeedsItsRight(): void {
		$this->overrideConfigValue( MainConfigNames::NamespaceProtection, [ NS_HELP => [ 'gadgets-edit' ] ] );

		$this->assertSame( [ 'gadgets-edit' ], $this->getRights( 'Help:Page' ) );
		$this->assertSame( [], $this->getRights( 'Page' ) );
		$this->assertSame( [ NS_HELP => [ 'gadgets-edit' ] ], $this->newRights()->getProtectedNamespaces() );
	}
}
