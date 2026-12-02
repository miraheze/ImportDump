<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteImportLogger;

/** @covers \Miraheze\RequestImport\Remote\RemoteImportLogger */
class RemoteImportLoggerTest extends MediaWikiUnitTestCase {

	public function testTheAddressOfTheWikiIsTheAddressOfItsApiWithoutTheScript(): void {
		$this->assertSame(
			'https://example.org/w/',
			RemoteImportLogger::getSourceUrl( 'https://example.org/w/api.php' )
		);
		$this->assertSame( 'https://example.org/', RemoteImportLogger::getSourceUrl( 'https://example.org/api.php' ) );
	}

	public function testAnAddressWithoutTheScriptIsKept(): void {
		$this->assertSame( 'https://example.org/api', RemoteImportLogger::getSourceUrl( 'https://example.org/api' ) );
	}
}
