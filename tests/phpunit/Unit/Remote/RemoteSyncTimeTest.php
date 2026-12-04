<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteSyncTime;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteSyncTime
 */
class RemoteSyncTimeTest extends MediaWikiUnitTestCase {

	public function testPartThatWasNeverReadStartsFromTheBeginning(): void {
		$this->assertNull( RemoteSyncTime::getStart( null ) );
	}

	public function testReadStartsADayBeforeWhereItReached(): void {
		$this->assertSame( '2020-01-01T00:00:00Z', RemoteSyncTime::getStart( '20200102000000' ) );
	}

	public function testStartIsNeverBeforeTheEpoch(): void {
		$this->assertSame( '1970-01-01T00:00:00Z', RemoteSyncTime::getStart( '19700101120000' ) );
	}
}
