<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteDeletedFile;
use function serialize;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteDeletedFile
 */
class RemoteDeletedFileTest extends MediaWikiUnitTestCase {

	/** @return array<string, mixed> */
	private function newEntry(): array {
		return [
			'name' => 'Gone.png',
			'timestamp' => '2020-01-02T03:04:05Z',
			'user' => 'Uploader',
			'description' => 'A reason',
			'size' => 123,
			'width' => 4,
			'height' => 5,
			'bitdepth' => 8,
			'mime' => 'image/png',
			'mediatype' => 'bitmap',
			'sha1' => 'abc',
		];
	}

	public function testVersionIsReadFromTheAnswer(): void {
		$file = RemoteDeletedFile::newFromApi( $this->newEntry() );

		$this->assertNotNull( $file );
		$this->assertSame( 'Gone.png', $file->name );
		$this->assertSame( 'Uploader', $file->user );
		$this->assertSame( 'A reason', $file->comment );
		$this->assertSame( 123, $file->size );
		$this->assertSame( 4, $file->width );
		$this->assertSame( 5, $file->height );
		$this->assertSame( 8, $file->bitDepth );
		$this->assertSame( 'image', $file->majorMime );
		$this->assertSame( 'png', $file->minorMime );
		$this->assertSame( 'BITMAP', $file->mediaType );
		$this->assertSame( 0, $file->deleted );
	}

	public function testHiddenUserAndSummaryAreKeptHidden(): void {
		$file = RemoteDeletedFile::newFromApi(
			[ 'userhidden' => true, 'commenthidden' => true ] + $this->newEntry()
		);

		$this->assertNotNull( $file );
		$this->assertSame( '', $file->user );
		$this->assertSame( '', $file->comment );
		$this->assertSame( 6, $file->deleted );
	}

	public function testTypeThatTheWikiDoesNotKnowIsLeftOut(): void {
		$file = RemoteDeletedFile::newFromApi( [ 'mime' => 'plain', 'mediatype' => 'odd' ] + $this->newEntry() );

		$this->assertNotNull( $file );
		$this->assertSame( 'unknown', $file->majorMime );
		$this->assertSame( 'unknown', $file->minorMime );
		$this->assertSame( '', $file->mediaType );
	}

	public function testVersionThatCannotBeKeptIsLeftOut(): void {
		$this->assertNull( RemoteDeletedFile::newFromApi( [ 'filehidden' => true ] + $this->newEntry() ) );
		$this->assertNull( RemoteDeletedFile::newFromApi( [ 'sha1' => '' ] + $this->newEntry() ) );
		$this->assertNull( RemoteDeletedFile::newFromApi( [ 'size' => 'big' ] + $this->newEntry() ) );
		$this->assertNull( RemoteDeletedFile::newFromApi( [ 'name' => '' ] + $this->newEntry() ) );
	}

	public function testMetadataIsKeptAsTheWikiGaveIt(): void {
		$metadata = [ [ 'name' => 'frames', 'value' => 1 ] ];
		$file = RemoteDeletedFile::newFromApi( [ 'metadata' => $metadata ] + $this->newEntry() );

		$this->assertNotNull( $file );
		$this->assertSame( serialize( $metadata ), $file->metadata );
	}

	public function testMetadataThatTheWikiDoesNotGiveIsEmpty(): void {
		$file = RemoteDeletedFile::newFromApi( $this->newEntry() );

		$this->assertNotNull( $file );
		$this->assertSame( '', $file->metadata );
	}
}
