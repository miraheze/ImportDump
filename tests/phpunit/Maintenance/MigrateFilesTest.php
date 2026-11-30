<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Maintenance;

use MediaWiki\FileRepo\LocalRepo;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\Tests\Maintenance\MaintenanceBaseTestCase;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\RequestImport\Maintenance\MigrateFiles;
use Miraheze\RequestImport\Storage\RequestStorage;
use Miraheze\RequestImport\Tests\UsesTempFileBackendTrait;
use Wikimedia\FileBackend\FileBackend;
use Wikimedia\FileBackend\FSFileBackend;
use Wikimedia\Mime\MimeAnalyzer;
use Wikimedia\ObjectCache\WANObjectCache;

/**
 * @group RequestImport
 * @group medium
 * @covers \Miraheze\RequestImport\Maintenance\MigrateFiles
 */
class MigrateFilesTest extends MaintenanceBaseTestCase {

	use UsesTempFileBackendTrait;

	private FileBackend $oldBackend;
	private string $oldDirectory;

	/** @inheritDoc */
	protected function getMaintenanceClass(): string {
		return MigrateFiles::class;
	}

	protected function setUp(): void {
		parent::setUp();

		$repo = new RepoGroup(
			[
				'class' => LocalRepo::class,
				'name' => 'temp',
				'backend' => new FSFileBackend( [
					'name' => 'temp-backend',
					'wikiId' => WikiMap::getCurrentWikiId(),
					'basePath' => $this->getNewTempDirectory(),
				] ),
			],
			[],
			WANObjectCache::newEmpty(),
			$this->createMock( MimeAnalyzer::class )
		);

		$this->setService( 'RepoGroup', $repo );
		$this->useTempFileBackend();

		$local = $repo->getLocalRepo();
		$this->oldBackend = $local->getBackend();
		$this->oldDirectory = $local->getZonePath( 'public' ) . '/ImportDump';

		$files = [ 'a.xml' => 'xml', 'unverified/b.xml' => 'unverified', 'c-images/1.png' => 'image' ];
		foreach ( $files as $name => $content ) {
			$this->assertStatusGood( $this->oldBackend->prepare( [
				'dir' => FileBackend::parentStoragePath( "{$this->oldDirectory}/$name" ),
			] ) );

			$this->assertStatusGood( $this->oldBackend->quickCreate( [
				'dst' => "{$this->oldDirectory}/$name",
				'content' => $content,
			] ) );
		}
	}

	private function getStorage(): RequestStorage {
		$storage = $this->getServiceContainer()->get( 'RequestImport.Storage' );
		'@phan-var RequestStorage $storage';
		return $storage;
	}

	public function testFilesAreCopiedWithTheirDirectories(): void {
		$this->expectOutputRegex( '/Copied 3 file\(s\)\. 0 failure\(s\)\./' );
		$this->maintenance->execute();

		$storage = $this->getStorage();
		$backend = $this->getFileBackend();
		$this->assertSame( 'xml', $backend->getFileContents( [ 'src' => $storage->getPath( 'a.xml' ) ] ) );
		$this->assertSame(
			'unverified',
			$backend->getFileContents( [ 'src' => $storage->getUnverifiedPath( 'b.xml' ) ] )
		);

		$this->assertSame(
			'image',
			$backend->getFileContents( [ 'src' => $storage->getPath( 'c-images/1.png' ) ] )
		);

		$this->assertTrue( $this->oldBackend->fileExists( [ 'src' => "{$this->oldDirectory}/a.xml" ] ) );
	}

	public function testOldFilesAreDeletedWhenAsked(): void {
		$this->maintenance->loadWithArgv( [ '--delete' ] );

		$this->expectOutputRegex( '/Copied 3 file\(s\)\. 0 failure\(s\)\./' );
		$this->maintenance->execute();

		$copied = $this->getStorage()->getPath( 'a.xml' );
		$this->assertTrue( $this->getFileBackend()->fileExists( [ 'src' => $copied ] ) );
		$this->assertFalse( $this->oldBackend->fileExists( [ 'src' => "{$this->oldDirectory}/a.xml" ] ) );
		$this->assertFalse( $this->oldBackend->fileExists( [ 'src' => "{$this->oldDirectory}/unverified/b.xml" ] ) );
	}

	public function testDryRunCopiesNothing(): void {
		$this->maintenance->loadWithArgv( [ '--dry-run' ] );

		$this->expectOutputRegex( '/Would copy 3 file\(s\)/' );
		$this->maintenance->execute();

		$copied = $this->getStorage()->getPath( 'a.xml' );
		$this->assertFalse( $this->getFileBackend()->fileExists( [ 'src' => $copied ] ) );
	}
}
