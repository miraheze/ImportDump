<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteLogEntry;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteLogEntry
 */
class RemoteLogEntryTest extends MediaWikiUnitTestCase {

	/** @return array<string, mixed> */
	private function newEvent(): array {
		return [
			'logid' => 12,
			'ns' => 2,
			'title' => 'User:Someone',
			'type' => 'rights',
			'action' => 'rights',
			'user' => 'Admin',
			'timestamp' => '2020-01-02T03:04:05Z',
			'comment' => 'A reason',
			'params' => [ 'newgroups' => [ 'sysop' ] ],
			'tags' => [ 'tag', '' ],
		];
	}

	public function testLineIsRead(): void {
		$entry = RemoteLogEntry::newFromApi( $this->newEvent() );

		$this->assertNotNull( $entry );
		$this->assertSame( 12, $entry->id );
		$this->assertSame( 'rights', $entry->type );
		$this->assertSame( 2, $entry->namespace );
		$this->assertSame( 'User:Someone', $entry->title );
		$this->assertSame( 'Admin', $entry->user );
		$this->assertSame( [ 'newgroups' => [ 'sysop' ] ], $entry->params );
		$this->assertSame( [ 'tag' ], $entry->tags );
	}

	public function testLineWithoutATimeCannotBeRead(): void {
		$event = $this->newEvent();
		unset( $event['timestamp'] );

		$this->assertNull( RemoteLogEntry::newFromApi( $event ) );
	}

	public function testHiddenPartsAreKept(): void {
		$event = $this->newEvent();
		unset( $event['title'], $event['user'], $event['comment'] );
		$event['actionhidden'] = true;
		$event['userhidden'] = true;
		$event['commenthidden'] = true;
		$event['suppressed'] = true;

		$entry = RemoteLogEntry::newFromApi( $event );

		$this->assertNotNull( $entry );
		$this->assertSame( '', $entry->title );
		$this->assertSame( '', $entry->user );
		$this->assertSame( '', $entry->comment );
		$this->assertSame( 15, $entry->deleted );
	}

	public function testPageOfTheLineIsRead(): void {
		$event = $this->newEvent();
		$event['logpage'] = 33;

		$this->assertSame( 33, RemoteLogEntry::newFromApi( $event )?->page );
	}

	public function testParametersOfAnOldWikiAreRead(): void {
		$event = $this->newEvent();
		unset( $event['params'] );
		$event['type'] = 'move';
		$event['move'] = [ 'new_title' => 'New', 'suppressedredirect' => '' ];

		$entry = RemoteLogEntry::newFromApi( $event );

		$this->assertSame( [ 'new_title' => 'New', 'suppressedredirect' => '' ], $entry?->params );
	}

	public function testLinesOfTextAreTheParametersOfAVeryOldWiki(): void {
		$event = $this->newEvent();
		unset( $event['params'] );
		$event['0'] = 'First';
		$event['1'] = 'Second';

		$this->assertSame( [ 'First', 'Second' ], RemoteLogEntry::newFromApi( $event )?->params );
	}
}
