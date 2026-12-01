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
	public function testParamsAreConverted( string $type, string $action, array $params, array $expected ): void {
		$this->assertSame( $expected, RemoteLogParams::convert( $type, $action, $params ) );
	}

	public static function provideConversions(): array {
		return [
			'move' => [
				'move', 'move',
				[ 'target_ns' => 0, 'target_title' => 'New', 'suppressredirect' => false ],
				[ '4::target' => 'New', '5::noredir' => '0' ],
			],
			'move without a redirect' => [
				'move', 'move_redir',
				[ 'target_title' => 'New', 'suppressredirect' => true ],
				[ '4::target' => 'New', '5::noredir' => '1' ],
			],
			'protect' => [
				'protect', 'protect',
				[ 'description' => '[edit=sysop]', 'cascade' => true ],
				[ '4::description' => '[edit=sysop]', '5::cascade' => 'cascade' ],
			],
			'unprotect' => [ 'protect', 'unprotect', [], [] ],
			'protection moved' => [
				'protect', 'move_prot',
				[ 'oldtitle_title' => 'Old' ],
				[ '4::oldtitle' => 'Old' ],
			],
			'block' => [
				'block', 'block',
				[ 'duration' => '1 week', 'flags' => [ 'nocreate', 'noemail' ] ],
				[ '5::duration' => '1 week', '6::flags' => 'nocreate,noemail' ],
			],
			'unblock' => [ 'block', 'unblock', [], [] ],
			'rights' => [
				'rights', 'rights',
				[ 'oldgroups' => [], 'newgroups' => [ 'sysop', 7 ] ],
				[ '4::oldgroups' => [], '5::newgroups' => [ 'sysop' ] ],
			],
			'merge' => [
				'merge', 'merge',
				[ 'dest_title' => 'Target', 'mergepoint' => '20200101000000' ],
				[ '4::dest' => 'Target', '5::mergepoint' => '20200101000000' ],
			],
			'delete' => [ 'delete', 'delete', [ 'anything' => 1 ], [] ],
		];
	}
}
