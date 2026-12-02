<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\MainConfigNames;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteIdType;
use function array_keys;
use function sort;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteIdMap
 */
class RemoteIdMapTest extends MediaWikiIntegrationTestCase {

	private const string SOURCE = 'https://example.org/w/api.php';

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValue( MainConfigNames::VirtualDomainsMapping, [
			'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
		] );
	}

	private function getMap(): RemoteIdMap {
		$map = $this->getServiceContainer()->getService( 'RequestImport.RemoteIdMap' );
		'@phan-var RemoteIdMap $map';
		return $map;
	}

	public function testIdsAreFoundAfterTheyAreSet(): void {
		$map = $this->getMap();
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::Page, [ 5 => 100, 7 => 101 ] );

		$this->assertSame( 100, $map->get( self::SOURCE, 'targetwiki', RemoteIdType::Page, 5 ) );
		$this->assertEquals(
			[ 5 => 100, 7 => 101 ],
			$map->getMany( self::SOURCE, 'targetwiki', RemoteIdType::Page, [ 5, 6, 7 ] )
		);
	}

	public function testIdThatWasNotSetIsNull(): void {
		$this->assertNull( $this->getMap()->get( self::SOURCE, 'targetwiki', RemoteIdType::Page, 99 ) );
	}

	public function testSettingAnIdAgainReplacesIt(): void {
		$map = $this->getMap();
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::Revision, [ 3 => 30 ] );
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::Revision, [ 3 => 31 ] );

		$this->assertSame( 31, $map->get( self::SOURCE, 'targetwiki', RemoteIdType::Revision, 3 ) );
	}

	public function testWikisAndTypesAreKeptApart(): void {
		$map = $this->getMap();
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::Page, [ 1 => 10 ] );
		$map->setMany( self::SOURCE, 'otherwiki', RemoteIdType::Page, [ 1 => 20 ] );
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::Log, [ 1 => 30 ] );
		$map->setMany( 'https://other.example/api.php', 'targetwiki', RemoteIdType::Page, [ 1 => 40 ] );

		$this->assertSame( 10, $map->get( self::SOURCE, 'targetwiki', RemoteIdType::Page, 1 ) );
		$this->assertSame( 20, $map->get( self::SOURCE, 'otherwiki', RemoteIdType::Page, 1 ) );
		$this->assertSame( 30, $map->get( self::SOURCE, 'targetwiki', RemoteIdType::Log, 1 ) );
		$this->assertSame( 40, $map->get( 'https://other.example/api.php', 'targetwiki', RemoteIdType::Page, 1 ) );
	}

	public function testManyIdsAreHandledInBatches(): void {
		$pairs = [];
		for ( $id = 1; $id <= 1200; $id++ ) {
			$pairs[$id] = $id + 5000;
		}

		$map = $this->getMap();
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::File, $pairs );

		$found = $map->getMany( self::SOURCE, 'targetwiki', RemoteIdType::File, array_keys( $pairs ) );
		$this->assertEquals( $pairs, $found );
	}

	public function testSettingNothingDoesNothing(): void {
		$map = $this->getMap();
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::Page, [] );

		$this->assertSame( [], $map->getMany( self::SOURCE, 'targetwiki', RemoteIdType::Page, [] ) );
	}

	public function testClearOnlyForgetsOneWikiIntoOneTarget(): void {
		$map = $this->getMap();
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::Page, [ 1 => 10 ] );
		$map->setMany( self::SOURCE, 'otherwiki', RemoteIdType::Page, [ 1 => 20 ] );

		$map->clear( self::SOURCE, 'targetwiki' );

		$this->assertNull( $map->get( self::SOURCE, 'targetwiki', RemoteIdType::Page, 1 ) );
		$this->assertSame( 20, $map->get( self::SOURCE, 'otherwiki', RemoteIdType::Page, 1 ) );
	}

	public function testEverythingOfAKindCanBeListed(): void {
		$map = $this->getMap();
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::User, [ 5 => 100, 7 => 101 ] );
		$map->setMany( 'https://other.example/w/api.php', 'targetwiki', RemoteIdType::User, [ 5 => 200 ] );

		$this->assertEquals(
			[ 100, 101 ],
			$this->sorted( $map->getAllLocalIds( self::SOURCE, 'targetwiki', RemoteIdType::User ) )
		);
		$this->assertEquals(
			[ 100, 101, 200 ],
			$this->sorted( $map->getAllLocalIds( null, 'targetwiki', RemoteIdType::User ) )
		);
		$this->assertSame(
			[ 5 => 100, 7 => 101 ],
			$map->getAllPairs( self::SOURCE, 'targetwiki', RemoteIdType::User )
		);
	}

	public function testWhereAnAccountCameFromIsFound(): void {
		$map = $this->getMap();
		$map->setMany( self::SOURCE, 'targetwiki', RemoteIdType::User, [ 5 => 100 ] );

		$this->assertSame(
			[ 'source' => self::SOURCE, 'remoteId' => 5 ],
			$map->findSource( 'targetwiki', RemoteIdType::User, 100 )
		);
		$this->assertNull( $map->findSource( 'targetwiki', RemoteIdType::User, 999 ) );
	}

	/**
	 * @param list<int> $ids
	 * @return list<int>
	 */
	private function sorted( array $ids ): array {
		sort( $ids );
		return $ids;
	}
}
