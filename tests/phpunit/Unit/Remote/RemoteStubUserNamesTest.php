<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteStubUserNames;
use Miraheze\RequestImport\Remote\RemoteUserImporter;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteStubUserNames
 * @covers \Miraheze\RequestImport\Remote\RemoteUserImporter::getRemoteName
 */
class RemoteStubUserNamesTest extends MediaWikiUnitTestCase {

	public function testUserWithAnAccountKeepsTheirName(): void {
		$names = new RemoteStubUserNames( 'imported', false, [ 'Alice' => 'Alice' ] );
		$this->assertSame( 'Alice', $names->applyPrefix( 'Alice' ) );
	}

	public function testUserWithTheNameOfAnotherUserGetsTheAccountWithTheSuffix(): void {
		$names = new RemoteStubUserNames( 'imported', false, [ 'Alice' => 'Alice@conflict' ] );
		$this->assertSame( 'Alice@conflict', $names->applyPrefix( 'Alice' ) );
		$this->assertSame( 'imported>Bob', $names->applyPrefix( 'Bob' ) );
	}

	public function testTheSuffixIsTakenOffToGetTheNameOnTheImportedWiki(): void {
		$this->assertSame( 'Alice', RemoteUserImporter::getRemoteName( 'Alice@conflict' ) );
		$this->assertSame( 'Alice', RemoteUserImporter::getRemoteName( 'Alice' ) );
	}
}
