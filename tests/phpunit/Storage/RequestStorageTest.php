<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Storage;

use MediaWiki\Config\ConfigException;
use MediaWiki\Config\HashConfig;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\FileBackend\FileBackendGroup;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Storage\RequestStorage;
use Wikimedia\FileBackend\FSFileBackend;
use function file_put_contents;

/**
 * @group RequestImport
 * @group medium
 * @covers \Miraheze\RequestImport\Storage\RequestStorage
 */
class RequestStorageTest extends MediaWikiIntegrationTestCase {

	private function newStorage( FileBackendGroup $group, string $directory, string $backend ): RequestStorage {
		return new RequestStorage(
			$group,
			new ServiceOptions(
				RequestStorage::CONSTRUCTOR_OPTIONS,
				new HashConfig( [
					ConfigNames::Directory => $directory,
					ConfigNames::FileBackend => $backend,
				] )
			)
		);
	}

	private function newDirectoryStorage( string $directory ): RequestStorage {
		return $this->newStorage( $this->getServiceContainer()->getFileBackendGroup(), $directory, '' );
	}

	private function newTempFile( string $content ): string {
		$path = $this->getNewTempFile();
		file_put_contents( $path, $content );
		return $path;
	}

	public function testPathsAreInTheContainer(): void {
		$storage = $this->newDirectoryStorage( $this->getNewTempDirectory() );
		$root = $storage->getRoot();

		$this->assertSame( "$root/a.xml", $storage->getPath( 'a.xml' ) );
		$this->assertSame( "$root/unverified/a.xml", $storage->getUnverifiedPath( 'a.xml' ) );
		$this->assertSame( "$root/archive/a.xml", $storage->getArchivePath( 'a.xml' ) );
	}

	public function testBackendIsRefusedWithoutADirectoryOrBackend(): void {
		$this->expectException( ConfigException::class );
		$this->newDirectoryStorage( '' )->getBackend();
	}

	public function testNamedBackendIsUsed(): void {
		$named = new FSFileBackend( [
			'name' => 'named-backend',
			'wikiId' => WikiMap::getCurrentWikiId(),
			'basePath' => $this->getNewTempDirectory(),
		] );

		$group = $this->createMock( FileBackendGroup::class );
		$group->method( 'get' )->willReturnMap( [ [ 'named', $named ] ] );

		$this->assertSame( $named, $this->newStorage( $group, '', 'named' )->getBackend() );
	}

	public function testPreparedDirectoryIsClosedToTheWeb(): void {
		$directory = $this->getNewTempDirectory();
		$storage = $this->newDirectoryStorage( $directory );

		$this->assertStatusGood( $storage->prepare( $storage->getRoot() . '/unverified' ) );
		$this->assertDirectoryExists( "$directory/unverified" );
		$this->assertFileExists( "$directory/.htaccess" );
		$this->assertFileDoesNotExist( "$directory/unverified/index.html" );
	}

	public function testPublishedLocalFileArchivesWhatWasThere(): void {
		$storage = $this->newDirectoryStorage( $this->getNewTempDirectory() );
		$backend = $storage->getBackend();

		$path = $storage->getPath( 'a.xml' );
		$archive = $storage->getArchivePath( 'a.xml' );

		$this->assertStatusGood( $storage->publishLocalFile( $this->newTempFile( 'one' ), $path, $archive ) );
		$this->assertSame( 'one', $backend->getFileContents( [ 'src' => $path ] ) );
		$this->assertFalse( $backend->fileExists( [ 'src' => $archive ] ) );

		$this->assertStatusGood( $storage->publishLocalFile( $this->newTempFile( 'two' ), $path, $archive ) );
		$this->assertSame( 'two', $backend->getFileContents( [ 'src' => $path ] ) );
		$this->assertSame( 'one', $backend->getFileContents( [ 'src' => $archive ] ) );
	}

	public function testPublishIsRefusedWhenTheArchiveIsTaken(): void {
		$storage = $this->newDirectoryStorage( $this->getNewTempDirectory() );
		$path = $storage->getPath( 'a.xml' );
		$archive = $storage->getArchivePath( 'a.xml' );

		$this->assertStatusGood( $storage->publishLocalFile( $this->newTempFile( 'one' ), $path, $archive ) );
		$this->assertStatusGood( $storage->publishLocalFile( $this->newTempFile( 'two' ), $path, $archive ) );
		$this->assertStatusNotOK( $storage->publishLocalFile( $this->newTempFile( 'three' ), $path, $archive ) );

		$this->assertSame( 'two', $storage->getBackend()->getFileContents( [ 'src' => $path ] ) );
	}

	public function testPublishedStoredFileIsMoved(): void {
		$storage = $this->newDirectoryStorage( $this->getNewTempDirectory() );
		$backend = $storage->getBackend();

		$source = $storage->getUnverifiedPath( 'a.xml' );
		$this->assertStatusGood( $storage->prepare( $storage->getRoot() . '/unverified' ) );
		$this->assertStatusGood( $backend->quickCreate( [ 'dst' => $source, 'content' => 'stored' ] ) );

		$path = $storage->getPath( 'a.xml' );
		$this->assertStatusGood( $storage->publishStoredFile( $source, $path, $storage->getArchivePath( 'a.xml' ) ) );

		$this->assertSame( 'stored', $backend->getFileContents( [ 'src' => $path ] ) );
		$this->assertFalse( $backend->fileExists( [ 'src' => $source ] ) );
	}
}
