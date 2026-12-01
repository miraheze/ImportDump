<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteRevision;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteRevision
 */
class RemoteRevisionTest extends MediaWikiUnitTestCase {

	private const array PAGE = [ 'pageid' => 7, 'ns' => 12, 'title' => 'Help:Page' ];

	/** @return array<string, mixed> */
	private function newApiRevision(): array {
		return [
			'revid' => 90,
			'parentid' => 89,
			'minor' => true,
			'user' => 'Writer',
			'timestamp' => '2020-01-02T03:04:05Z',
			'comment' => 'A summary',
			'sha1' => 'abc',
			'tags' => [ 'mw-reverted', '' ],
			'slots' => [
				'main' => [ 'contentmodel' => 'wikitext', 'contentformat' => 'text/x-wiki', 'content' => 'Text' ],
				'other' => [ 'contentmodel' => 'json', 'content' => '{}' ],
			],
		];
	}

	public function testEditIsRead(): void {
		$revision = RemoteRevision::newFromApi( self::PAGE, $this->newApiRevision() );

		$this->assertNotNull( $revision );
		$this->assertSame( 90, $revision->id );
		$this->assertSame( 7, $revision->pageId );
		$this->assertSame( 12, $revision->namespace );
		$this->assertSame( 'Help:Page', $revision->title );
		$this->assertSame( 'Writer', $revision->user );
		$this->assertSame( 'A summary', $revision->comment );
		$this->assertTrue( $revision->minor );
		$this->assertSame( [ 'mw-reverted' ], $revision->tags );
		$this->assertSame(
			[ 'content' => 'Text', 'model' => 'wikitext', 'format' => 'text/x-wiki' ],
			$revision->slots['main']
		);
		$this->assertSame( 'json', $revision->slots['other']['model'] );
	}

	public function testEditWithHiddenTextIsMadeWithoutTextAndStaysHidden(): void {
		$data = $this->newApiRevision();
		unset( $data['slots']['main'] );
		$data['texthidden'] = true;

		$revision = RemoteRevision::newFromApi( self::PAGE, $data );

		$this->assertNotNull( $revision );
		$this->assertSame( '', $revision->slots['main']['content'] );
		$this->assertSame( 1, $revision->deleted );
	}

	public function testEditWithoutAMainSlotIsHidden(): void {
		$data = $this->newApiRevision();
		unset( $data['slots']['main'] );

		$revision = RemoteRevision::newFromApi( self::PAGE, $data );

		$this->assertNotNull( $revision );
		$this->assertSame( 1, $revision->deleted );
	}

	public function testEditThatIsNotHiddenHasNothingDeleted(): void {
		$revision = RemoteRevision::newFromApi( self::PAGE, $this->newApiRevision() );

		$this->assertNotNull( $revision );
		$this->assertSame( 0, $revision->deleted );
	}

	public function testSuppressedEditKeepsItsFlag(): void {
		$data = $this->newApiRevision();
		$data['suppressed'] = true;

		$revision = RemoteRevision::newFromApi( self::PAGE, $data );

		$this->assertNotNull( $revision );
		$this->assertSame( 8, $revision->deleted );
	}

	public function testEditWithoutAnIdCannotBeRead(): void {
		$data = $this->newApiRevision();
		unset( $data['revid'] );

		$this->assertNull( RemoteRevision::newFromApi( self::PAGE, $data ) );
	}

	public function testHiddenUserCommentAndHashAreLeftEmpty(): void {
		$data = $this->newApiRevision();
		$data['userhidden'] = true;
		$data['commenthidden'] = true;
		$data['sha1hidden'] = true;

		$revision = RemoteRevision::newFromApi( self::PAGE, $data );

		$this->assertNotNull( $revision );
		$this->assertSame( '', $revision->user );
		$this->assertSame( '', $revision->comment );
		$this->assertSame( '', $revision->sha1 );
		$this->assertSame( 6, $revision->deleted );
	}

	public function testTextOnTheEditOfAWikiWithoutSlotsIsTheMainSlot(): void {
		$data = $this->newApiRevision();
		unset( $data['slots'] );
		$data += [ 'content' => 'Old text', 'contentmodel' => 'wikitext', 'contentformat' => 'text/x-wiki' ];

		$revision = RemoteRevision::newFromApi( self::PAGE, $data );

		$this->assertNotNull( $revision );
		$this->assertSame( 'Old text', $revision->slots['main']['content'] );
	}
}
