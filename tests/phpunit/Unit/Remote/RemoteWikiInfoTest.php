<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use Miraheze\RequestImport\Remote\RemoteWikiInfo;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteWikiInfo
 */
class RemoteWikiInfoTest extends MediaWikiUnitTestCase {

	public function testReadsTheSiteInfo(): void {
		$info = RemoteWikiInfo::newFromSiteInfo( 'https://example.org/w/api.php', [
			'query' => [
				'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
				'rightsinfo' => [
					'url' => 'https://creativecommons.org/licenses/by-sa/4.0/',
					'text' => 'CC BY-SA 4.0',
				],
				'statistics' => [ 'pages' => 1200, 'edits' => 9800, 'images' => 30 ],
				'namespaces' => [
					'0' => [ 'id' => 0, 'name' => '', 'canonical' => '', 'content' => true ],
					'3000' => [ 'id' => 3000, 'name' => 'Guides', 'canonical' => 'Guides', 'content' => false ],
					'broken' => 'not a namespace',
				],
				'extensions' => [
					[ 'type' => 'parserhook', 'name' => 'Scribunto' ],
					[ 'type' => 'parserhook', 'name' => 'Cite' ],
					[ 'type' => 'other' ],
				],
			],
		] );

		$this->assertSame( 'https://example.org/w/api.php', $info->apiUrl );
		$this->assertSame( 'Example', $info->siteName );
		$this->assertSame( 'MediaWiki 1.43.0', $info->generator );
		$this->assertSame( 'en', $info->language );
		$this->assertSame( 'CC BY-SA 4.0', $info->rightsText );
		$this->assertSame( 'https://creativecommons.org/licenses/by-sa/4.0/', $info->rightsUrl );
		$this->assertSame( 1200, $info->pages );
		$this->assertSame( 9800, $info->revisions );
		$this->assertSame( 30, $info->files );
		$this->assertSame( [ 'Cite', 'Scribunto' ], $info->extensions );
		$this->assertSame(
			[
				0 => [ 'name' => '', 'canonical' => '', 'content' => true ],
				3000 => [ 'name' => 'Guides', 'canonical' => 'Guides', 'content' => false ],
			],
			$info->namespaces
		);
	}

	public function testMissingPartsAreEmpty(): void {
		$info = RemoteWikiInfo::newFromSiteInfo( 'https://example.org/w/api.php', [
			'query' => [ 'general' => [ 'generator' => 'MediaWiki 1.39.1' ] ],
		] );

		$this->assertSame( '', $info->rightsUrl );
		$this->assertSame( '', $info->rightsText );
		$this->assertSame( 0, $info->pages );
		$this->assertSame( [], $info->namespaces );
		$this->assertSame( [], $info->extensions );
	}

	/** @dataProvider provideOtherAnswers */
	public function testAnswerThatIsNotFromMediaWikiIsRefused( array $response ): void {
		try {
			RemoteWikiInfo::newFromSiteInfo( 'https://example.org/api.php', $response );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::ApiNotFound, $e->kind );
			return;
		}

		$this->fail( 'The answer was accepted' );
	}

	public static function provideOtherAnswers(): array {
		return [
			'nothing' => [ [] ],
			'no general part' => [ [ 'query' => [ 'pages' => [] ] ] ],
			'other software' => [ [ 'query' => [ 'general' => [ 'generator' => 'Wiki.js 2.5' ] ] ] ],
			'no generator' => [ [ 'query' => [ 'general' => [ 'sitename' => 'Example' ] ] ] ],
		];
	}
}
