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

	/** @dataProvider provideFileUrls */
	public function testFileUrlIsAskedForTheOriginalOnFandomOnly( string $wiki, string $url, string $expected ): void {
		$this->assertSame( $expected, RemotePlatforms::find( $wiki )->getFileUrl( $url ) );
	}

	public static function provideFileUrls(): array {
		return [
			'fandom without a query' => [
				'https://terraria.fandom.com/wiki/Main_Page',
				'https://static.wikia.nocookie.net/terraria/images/a/a1/A.png/revision/latest',
				'https://static.wikia.nocookie.net/terraria/images/a/a1/A.png/revision/latest?format=original',
			],
			'fandom with a query' => [
				'https://terraria.fandom.com/wiki/Main_Page',
				'https://static.wikia.nocookie.net/terraria/images/a/a1/A.png/revision/latest?cb=1',
				'https://static.wikia.nocookie.net/terraria/images/a/a1/A.png/revision/latest?cb=1&format=original',
			],
			'fandom webp is left as it is' => [
				'https://terraria.fandom.com/wiki/Main_Page',
				'https://static.wikia.nocookie.net/terraria/images/a/a1/A.webp/revision/latest',
				'https://static.wikia.nocookie.net/terraria/images/a/a1/A.webp/revision/latest',
			],
			'another service' => [
				'https://terraria.wiki.gg/wiki/Terraria_Wiki',
				'https://terraria.wiki.gg/images/A.png',
				'https://terraria.wiki.gg/images/A.png',
			],
		];
	}

	public function testOnlyFandomHasLinkedVideos(): void {
		$fandom = RemotePlatforms::find( 'https://terraria.fandom.com/wiki/Main_Page' );

		$this->assertTrue( $fandom->isLinkedVideo( 'video/youtube', 'VIDEO' ) );
		$this->assertTrue( $fandom->isLinkedVideo( 'video/youtube', 'video' ) );
		$this->assertFalse( $fandom->isLinkedVideo( 'video/ogg', 'VIDEO' ) );
		$this->assertFalse( RemotePlatform::newGeneric()->isLinkedVideo( 'video/youtube', 'VIDEO' ) );
	}

	public function testDownloadAddressHasTheTimeAfterTheOtherParameters(): void {
		$fandom = RemotePlatforms::find( 'https://terraria.fandom.com/wiki/Main_Page' );
		$other = RemotePlatforms::find( 'https://terraria.wiki.gg/wiki/Terraria_Wiki' );

		$this->assertSame(
			'https://static.wikia.nocookie.net/a/A.png/revision/latest?cb=1&format=original&purge=5',
			$fandom->getDownloadUrl( 'https://static.wikia.nocookie.net/a/A.png/revision/latest?cb=1', 5 )
		);
		$this->assertSame(
			'https://static.wikia.nocookie.net/a/A.webp?purge=5',
			$fandom->getDownloadUrl( 'https://static.wikia.nocookie.net/a/A.webp', 5 )
		);
		$this->assertSame(
			'https://terraria.wiki.gg/images/A.png?purge=5',
			$other->getDownloadUrl( 'https://terraria.wiki.gg/images/A.png', 5 )
		);
	}

	public function testOnlyFandomIsLoggedInToAtItsOwnAddress(): void {
		$fandom = RemotePlatforms::find( 'https://terraria.fandom.com/wiki/Main_Page' );

		$this->assertSame( RemotePlatform::FANDOM_LOGIN_URL, $fandom->getLoginUrl() );
		$this->assertNull( RemotePlatforms::find( 'https://terraria.wiki.gg/wiki/Terraria_Wiki' )->getLoginUrl() );
		$this->assertNull( RemotePlatform::newGeneric()->getLoginUrl() );
	}

	public function testOnlyFandomIsTrustedWithAHashThatIsNotTheSame(): void {
		$this->assertTrue( RemotePlatforms::find( 'https://terraria.fandom.com/' )->ignoresHash() );
		$this->assertFalse( RemotePlatforms::find( 'https://terraria.wiki.gg/' )->ignoresHash() );
		$this->assertFalse( RemotePlatform::newGeneric()->ignoresHash() );
	}

	public function testFilesOfFandomAreAskedForFromFandom(): void {
		$files = RemotePlatforms::find( 'https://static.wikia.nocookie.net/terraria/images/a/A.png' );

		$this->assertSame( 'fandom', $files->name );
		$this->assertSame( 'https://fandom.com', $files->getReferer() );
		$this->assertNull( RemotePlatforms::find( 'https://terraria.wiki.gg/images/A.png' )->getReferer() );
	}
}
