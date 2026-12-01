<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteProtection;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteProtection
 */
class RemoteProtectionTest extends MediaWikiUnitTestCase {

	public function testRestrictionsOfAPageAreRead(): void {
		$protection = RemoteProtection::newFromPage( [
			'ns' => 0,
			'title' => 'Main Page',
			'protection' => [
				[ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity', 'cascade' => true ],
				[ 'type' => 'move', 'level' => 'autoconfirmed', 'expiry' => '2099-01-01T00:00:00Z' ],
			],
		] );

		$this->assertNotNull( $protection );
		$this->assertTrue( $protection->exists );
		$this->assertTrue( $protection->cascade );
		$this->assertSame( [ 'level' => 'sysop', 'expiry' => 'infinity' ], $protection->restrictions['edit'] );
		$this->assertSame( '2099-01-01T00:00:00Z', $protection->restrictions['move']['expiry'] );
	}

	public function testRestrictionsFromAnotherPageAreNotItsOwn(): void {
		$protection = RemoteProtection::newFromPage( [
			'ns' => 0,
			'title' => 'Included',
			'protection' => [
				[ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity', 'source' => 'Cascading page' ],
			],
		] );

		$this->assertNull( $protection );
	}

	public function testPageWithoutRestrictionsIsLeftOut(): void {
		$this->assertNull( RemoteProtection::newFromPage( [ 'ns' => 0, 'title' => 'Plain', 'protection' => [] ] ) );
	}

	public function testRestrictionOfATitleIsRead(): void {
		$protection = RemoteProtection::newFromTitle( [
			'ns' => 0,
			'title' => 'Not yet',
			'level' => 'sysop',
			'expiry' => 'infinity',
			'timestamp' => '2020-01-01T00:00:00Z',
			'comment' => 'Salted',
		] );

		$this->assertNotNull( $protection );
		$this->assertFalse( $protection->exists );
		$this->assertSame( 'Salted', $protection->reason );
		$this->assertSame( 'sysop', $protection->restrictions['create']['level'] );
	}

	public function testHiddenReasonOfATitleIsLeftEmpty(): void {
		$protection = RemoteProtection::newFromTitle( [
			'ns' => 0,
			'title' => 'Not yet',
			'level' => 'sysop',
			'comment' => 'Secret',
			'commenthidden' => true,
		] );

		$this->assertNotNull( $protection );
		$this->assertSame( '', $protection->reason );
	}

	public function testPageIdIsKept(): void {
		$page = [
			'pageid' => 42,
			'ns' => 0,
			'title' => 'Main Page',
			'protection' => [ [ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity' ] ],
		];

		$this->assertSame( 42, RemoteProtection::newFromPage( $page )?->pageId );
		$this->assertSame( 0, RemoteProtection::newFromMissingPage( [
			'ns' => 0,
			'title' => 'Not yet',
			'protection' => [ [ 'type' => 'create', 'level' => 'sysop', 'expiry' => 'infinity' ] ],
		] )?->pageId );
	}
}
