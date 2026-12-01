<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteIdType;
use Miraheze\RequestImport\Remote\RemoteTargetPreparer;
use Miraheze\RequestImport\Remote\RemoteWikiCleaner;
use const NS_MAIN;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteWikiCleaner
 * @covers \Miraheze\RequestImport\Remote\RemoteTargetPreparer
 */
class RemoteWikiCleanerTest extends MediaWikiIntegrationTestCase {

	private const string SOURCE = 'https://example.org/w/api.php';

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValue( MainConfigNames::VirtualDomainsMapping, [
			'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
		] );
	}

	private function getCleaner(): RemoteWikiCleaner {
		$cleaner = $this->getServiceContainer()->getService( 'RequestImport.RemoteWikiCleaner' );
		'@phan-var RemoteWikiCleaner $cleaner';

		return $cleaner;
	}

	private function getPreparer(): RemoteTargetPreparer {
		return new RemoteTargetPreparer(
			$this->getServiceContainer()->getConnectionProvider(),
			$this->getServiceContainer()->getService( 'RequestImport.HookRunner' ),
			$this->getServiceContainer()->getNamespaceInfo()
		);
	}

	public function testWikiWithPagesHasConflicts(): void {
		$this->editPage( 'Cleaner page', 'Text' );

		$preparer = $this->getPreparer();
		$conflicts = $preparer->findConflicts( WikiMap::getCurrentWikiId() );

		$this->assertContains( 'page', $conflicts );
		$this->assertContains( 'revision', $conflicts );
		$this->assertFalse( $preparer->isEmpty( WikiMap::getCurrentWikiId() ) );
	}

	public function testPagesAndEditsAndLogsAreRemoved(): void {
		$this->editPage( 'Cleaner page', 'Text' );
		$this->editPage( 'Cleaner page', 'More text' );
		$this->deletePage( $this->getServiceContainer()->getWikiPageFactory()
			->newFromTitle( Title::makeTitle( NS_MAIN, 'Cleaner page' ) ) );
		$this->editPage( 'Other cleaner page', 'Text' );

		$counts = $this->getCleaner()->clear( WikiMap::getCurrentWikiId() );

		$this->assertArrayHasKey( 'page', $counts );
		$this->assertArrayHasKey( 'archive', $counts );
		$this->assertArrayHasKey( 'logging', $counts );
		$this->assertArrayHasKey( 'comment', $counts );
		$this->assertTrue( $this->getPreparer()->isEmpty( WikiMap::getCurrentWikiId() ) );
	}

	public function testNumberingStartsOverAfterwards(): void {
		$this->editPage( 'Cleaner page', 'Text' );
		$this->editPage( 'Cleaner page', 'More text' );

		$this->getCleaner()->clear( WikiMap::getCurrentWikiId() );

		$status = $this->editPage( 'Fresh page', 'Text' );
		$page = $status->getNewRevision()?->getPageId();
		$this->assertSame( 1, $page );
		$this->assertSame( 1, $status->getNewRevision()?->getId() );
	}

	public function testWhatIsKnownOfEarlierImportsIsForgotten(): void {
		$map = $this->getServiceContainer()->getService( 'RequestImport.RemoteIdMap' );
		'@phan-var RemoteIdMap $map';
		$target = WikiMap::getCurrentWikiId();
		$map->setMany( self::SOURCE, $target, RemoteIdType::Page, [ 5 => 6 ] );
		$map->setMany( 'https://other.example.org/w/api.php', $target, RemoteIdType::Page, [ 7 => 8 ] );

		$this->getCleaner()->clear( $target );

		$this->assertSame( 0, $map->count( self::SOURCE, $target, RemoteIdType::Page ) );
		$this->assertSame( 0, $map->count( 'https://other.example.org/w/api.php', $target, RemoteIdType::Page ) );
	}
}
