<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemotePlatform;
use Miraheze\RequestImport\Remote\RemotePlatforms;

/**
 * @covers \Miraheze\RequestImport\Remote\RemotePlatform
 * @covers \Miraheze\RequestImport\Remote\RemotePlatforms
 */
class RemotePlatformTest extends MediaWikiUnitTestCase {

	/** @dataProvider provideWikis */
	public function testWikiIsFoundOnItsService( string $url, string $name ): void {
		$this->assertSame( $name, RemotePlatforms::find( $url )->name );
	}

	/** @return array<string, array{string, string}> */
	public static function provideWikis(): array {
		return [
			'fandom wiki' => [ 'https://terraria.fandom.com/wiki/Main_Page', 'fandom' ],
			'fandom wiki in another language' => [ 'https://terraria.fandom.com/de/wiki/Main_Page', 'fandom' ],
			'old fandom domain' => [ 'https://something.wikia.org/wiki/Main_Page', 'fandom' ],
			'wiki.gg wiki' => [ 'https://terraria.wiki.gg/wiki/Terraria_Wiki', 'wiki.gg' ],
			'other wiki' => [ 'https://example.org/wiki/Main_Page', 'generic' ],
			'a domain that only ends the same way' => [ 'https://notfandom.com/wiki/Main_Page', 'generic' ],
			'fandom in the path' => [ 'https://example.org/fandom.com/wiki/Main_Page', 'generic' ],
		];
	}

	public function testFandomApiIsAtTheTopOfTheWiki(): void {
		$platform = RemotePlatforms::find( 'https://terraria.fandom.com/wiki/Main_Page' );

		$this->assertSame(
			[ 'https://terraria.fandom.com/api.php' ],
			$platform->getApiCandidates( 'https://terraria.fandom.com/wiki/Main_Page' )
		);
	}

	public function testFandomApiOfAWikiInAnotherLanguageIsUnderItsLanguage(): void {
		$platform = RemotePlatforms::find( 'https://terraria.fandom.com/de/wiki/Main_Page' );

		$this->assertSame(
			[ 'https://terraria.fandom.com/de/api.php' ],
			$platform->getApiCandidates( 'https://terraria.fandom.com/de/wiki/Main_Page' )
		);
	}

	public function testWikiGgTriesTheNewPathFirst(): void {
		$platform = RemotePlatforms::find( 'https://terraria.wiki.gg/wiki/Terraria_Wiki' );

		$this->assertSame(
			[ 'https://terraria.wiki.gg/api.php', 'https://terraria.wiki.gg/w/api.php' ],
			$platform->getApiCandidates( 'https://terraria.wiki.gg/wiki/Terraria_Wiki' )
		);
	}

	public function testOtherWikisAreReadAsTheyAre(): void {
		$platform = RemotePlatform::newGeneric();

		$this->assertSame( [], $platform->getApiCandidates( 'https://example.org/wiki/Main_Page' ) );
		$this->assertSame( 0, $platform->delay );
		$this->assertSame( [], $platform->retryDelays );
	}
}
