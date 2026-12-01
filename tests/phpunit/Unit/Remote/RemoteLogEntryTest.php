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

	public function testLineWhoseActionIsHiddenCannotBeRead(): void {
		$event = $this->newEvent();
		$event['actionhidden'] = true;

		$this->assertNull( RemoteLogEntry::newFromApi( $event ) );
	}

	public function testLineWithoutATitleCannotBeRead(): void {
		$event = $this->newEvent();
		unset( $event['title'] );

		$this->assertNull( RemoteLogEntry::newFromApi( $event ) );
	}

	public function testHiddenUserAndCommentAreLeftEmpty(): void {
		$event = $this->newEvent();
		$event['userhidden'] = true;
		$event['commenthidden'] = true;

		$entry = RemoteLogEntry::newFromApi( $event );

		$this->assertNotNull( $entry );
		$this->assertSame( '', $entry->user );
		$this->assertSame( '', $entry->comment );
	}
}
