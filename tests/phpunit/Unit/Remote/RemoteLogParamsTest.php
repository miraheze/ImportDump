<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteLogParams;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteLogParams
 */
class RemoteLogParamsTest extends MediaWikiUnitTestCase {

	/** @dataProvider provideConversions */
	public function testParamsAreConverted( string $type, array $params, array $expected ): void {
		$this->assertSame( $expected, RemoteLogParams::convert( $type, $params ) );
	}

	public static function provideConversions(): array {
		return [
			'move' => [
				'move',
				[ 'target_ns' => 0, 'target_title' => 'New' ],
				[ '4::target' => 'New', '5::noredir' => 0 ],
			],
			'move of an old wiki without a redirect' => [
				'move',
				[ 'new_title' => 'New', 'suppressedredirect' => '' ],
				[ '4::target' => 'New', '5::noredir' => 1 ],
			],
			'protect' => [
				'protect',
				[ 'description' => '[edit=sysop]', 'cascade' => '' ],
				[ '4::description' => '[edit=sysop]', '5:bool:cascade' => true ],
			],
			'protect with details' => [
				'protect',
				[
					'description' => 'x',
					'details' => [ [ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinite' ] ],
				],
				[
					'4::description' => 'x',
					'5:bool:cascade' => false,
					'details' => [
						[ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinite', 'cascade' => false ],
					],
				],
			],
			'block' => [
				'block',
				[ 'duration' => '1 week', 'flags' => [ 'nocreate', 'noemail' ] ],
				[ '5::duration' => '1 week', '6::flags' => 'nocreate,noemail' ],
			],
			'patrol' => [
				'patrol',
				[ 'curid' => 5, 'previd' => 4 ],
				[ '4::curid' => 5, '5::previd' => 4, '6::auto' => 0 ],
			],
			'content model' => [
				'contentmodel',
				[ 'oldmodel' => 'wikitext', 'newmodel' => 'json' ],
				[ '4::oldmodel' => 'wikitext', '5::newmodel' => 'json' ],
			],
			'tag' => [
				'tag',
				[ 'revid' => 7, 'logid' => 0, 'tagsAdded' => [ 'a' ], 'tagsAddedCount' => 1 ],
				[ '4::revid' => 7, '5::logid' => 0, '6:list:tagsAdded' => [ 'a' ], '7:number:tagsAddedCount' => 1 ],
			],
			'tag management' => [
				'managetags',
				[ 'tag' => 'old', 'count' => 3 ],
				[ '4::tag' => 'old', '5:number:count' => 3 ],
			],
			'rename of a user' => [
				'renameuser',
				[ 'olduser' => 'A', 'newuser' => 'B', 'edits' => 12 ],
				[ '4::olduser' => 'A', '5::newuser' => 'B', '6::edits' => 12 ],
			],
			'visibility of edits' => [
				'delete',
				[ 'type' => 'revision', 'ids' => [ 5, 6 ], 'old' => [ 'bitmask' => 0 ], 'new' => [ 'bitmask' => 1 ] ],
				[ '4::type' => 'revision', '5::ids' => [ 5, 6 ], '6::ofield' => 0, '7::nfield' => 1 ],
			],
			'upload' => [
				'upload',
				[ 'img_sha1' => 'abc', 'img_timestamp' => '2020-01-02T03:04:05Z' ],
				[ 'img_sha1' => 'abc', 'img_timestamp' => '20200102030405' ],
			],
			'rights' => [
				'rights',
				[ 'oldgroups' => [], 'newgroups' => [ 'sysop' ] ],
				[ '4::oldgroups' => [], '5::newgroups' => [ 'sysop' ] ],
			],
			'rights of an old wiki' => [
				'rights',
				[ 'old' => '', 'new' => 'sysop, bureaucrat' ],
				[ '4::oldgroups' => [], '5::newgroups' => [ 'sysop', 'bureaucrat' ] ],
			],
			'merge' => [
				'merge',
				[ 'dest_title' => 'Target', 'mergepoint' => '2020-01-01T00:00:00Z' ],
				[ '4::dest' => 'Target', '5::mergepoint' => '20200101000000' ],
			],
			'a type that is not known stays as it is' => [
				'newusers',
				[ 'userid' => 5 ],
				[ 'userid' => 5 ],
			],
		];
	}

	public function testLinesOfTextAreFound(): void {
		$this->assertSame( "First\nSecond", RemoteLogParams::getLegacy( [ 'First', 'Second' ] ) );
	}

	public function testNamedParametersAreNotLines(): void {
		$this->assertNull( RemoteLogParams::getLegacy( [ 'a' => 1 ] ) );
		$this->assertNull( RemoteLogParams::getLegacy( [] ) );
	}
}
