<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteFileVersion;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteFileVersion
 */
class RemoteFileVersionTest extends MediaWikiUnitTestCase {

	/** @return array<string, mixed> */
	private function newInfo(): array {
		return [
			'timestamp' => '2020-01-02T03:04:05Z',
			'user' => 'Uploader',
			'comment' => 'A summary',
			'url' => 'https://files.example.org/a.png',
			'size' => 120,
			'sha1' => 'abc123',
		];
	}

	public function testVersionIsRead(): void {
		$version = RemoteFileVersion::newFromApi( 'A.png', $this->newInfo() );

		$this->assertNotNull( $version );
		$this->assertSame( 'A.png', $version->name );
		$this->assertSame( 'https://files.example.org/a.png', $version->url );
		$this->assertSame( 'Uploader', $version->user );
		$this->assertSame( 120, $version->size );
		$this->assertSame( 'abc123', $version->sha1 );
	}

	public function testHiddenVersionCannotBeRead(): void {
		$info = $this->newInfo();
		$info['filehidden'] = true;

		$this->assertNull( RemoteFileVersion::newFromApi( 'A.png', $info ) );
	}

	public function testVersionWithoutAnAddressCannotBeRead(): void {
		$info = $this->newInfo();
		unset( $info['url'] );

		$this->assertNull( RemoteFileVersion::newFromApi( 'A.png', $info ) );
	}

	public function testHiddenUserAndCommentAreLeftEmpty(): void {
		$info = $this->newInfo();
		$info['userhidden'] = true;
		$info['commenthidden'] = true;

		$version = RemoteFileVersion::newFromApi( 'A.png', $info );

		$this->assertNotNull( $version );
		$this->assertSame( '', $version->user );
		$this->assertSame( '', $version->comment );
	}
}
