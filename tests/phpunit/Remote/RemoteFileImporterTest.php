<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\FileRepo\File\LocalFile;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteImportResult;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Tests\Unit\Remote\FakeRemoteFetcher;
use function base64_decode;
use function bin2hex;
use function json_encode;
use function random_bytes;
use function sha1;
use const NS_FILE;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteFileImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteFileReader
 */
class RemoteFileImporterTest extends MediaWikiIntegrationTestCase {

	/** @var list<array{int, int}> How far the import said it was after each file. */
	private array $progress = [];

	/** The name of the file, which differs per test as the stored files outlast the database of a test. */
	private string $fileName = '';

	private const string API = 'https://example.org/w/api.php';
	private const string QUERY = self::API . '?action=query&format=json&formatversion=2';
	private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5E'
		. 'rkJggg==';

	protected function setUp(): void {
		parent::setUp();

		$this->fileName = 'Remote test ' . bin2hex( random_bytes( 6 ) ) . '.png';
		$this->overrideConfigValues( [
			MainConfigNames::VirtualDomainsMapping => [
				'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
			],
			MainConfigNames::EnableUploads => true,
			ConfigNames::RemoteMaxFileSize => 1000,
		] );
	}

	/**
	 * @param string $body
	 * @param array<string, mixed> $version Changes to what the wiki says about the only version of the file.
	 */
	private function import( string $body, array $version ): RemoteImportResult {
		$info = [
			'timestamp' => '2020-01-02T03:04:05Z',
			'user' => 'RemoteUploader',
			'comment' => 'Uploaded remotely',
			'url' => 'https://files.example.org/a.png',
			'size' => 100,
			'sha1' => sha1( $body ),
		];

		$this->setService( 'RequestImport.RemoteFetcher', new FakeRemoteFetcher( [
			self::QUERY . '&list=allimages' => json_encode( [
				'query' => [ 'allimages' => [ [ 'name' => $this->fileName ] ] ],
			] ),
			self::QUERY . '&prop=imageinfo' => json_encode( [
				'query' => [ 'pages' => [ [ 'imageinfo' => [ $version + $info ] ] ] ],
			] ),
			self::QUERY . '&list=allrevisions' => json_encode( [ 'query' => [ 'allrevisions' => [] ] ] ),
			self::QUERY . '&meta=siteinfo' => json_encode( [
				'query' => [
					'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
					'namespaces' => [ '6' => [ 'name' => 'File', 'canonical' => 'File', 'content' => false ] ],
					'statistics' => [ 'pages' => 0, 'edits' => 0, 'images' => 1 ],
				],
			] ),
			'https://files.example.org/a.png' => $body,
		] ) );

		$importer = $this->getServiceContainer()->getService( 'RequestImport.RemoteImporter' );
		'@phan-var RemoteImporter $importer';

		$remote = new RemoteRequest( 0, self::API, 'Example', '', '', 0, 0, 1, RemoteImportOptions::none() );

		return $importer->import(
			0,
			$remote,
			WikiMap::getCurrentWikiId(),
			'remote',
			function ( int $done, int $total ): void {
				$this->progress[] = [ $done, $total ];
			},
			true,
			null,
			null,
			0,
			false
		);
	}

	private function getFile(): LocalFile {
		$file = $this->getServiceContainer()->getRepoGroup()->getLocalRepo()
			->newFile( Title::makeTitle( NS_FILE, $this->fileName ) );

		$this->assertInstanceOf( LocalFile::class, $file );
		return $file;
	}

	public function testFileIsUploadedWithItsOriginalTimeAndUploader(): void {
		$result = $this->import( base64_decode( self::PNG ), [] );

		$this->assertSame( 1, $result->filesAdded );
		$this->assertSame( 0, $result->filesSkipped );

		$file = $this->getFile();
		$this->assertTrue( $file->exists() );
		$this->assertSame( '20200102030405', $file->getTimestamp() );
		$uploader = $file->getUploader();
		$this->assertNotNull( $uploader );
		$this->assertSame( 'remote>RemoteUploader', $uploader->getName() );
		$this->assertContains( [ 1, 1 ], $this->progress );
	}

	public function testFileThatIsAlreadyHereIsNotUploadedAgain(): void {
		$first = $this->import( base64_decode( self::PNG ), [] );
		$this->assertSame( 1, $first->filesAdded );

		$result = $this->import( base64_decode( self::PNG ), [] );

		$this->assertSame( 0, $result->filesAdded );
		$this->assertSame( 0, $result->filesSkipped );
	}

	public function testFileThatDoesNotMatchItsHashIsLeftOut(): void {
		$result = $this->import( base64_decode( self::PNG ), [ 'sha1' => sha1( 'something else' ) ] );

		$this->assertSame( 0, $result->filesAdded );
		$this->assertSame( 1, $result->filesSkipped );
		$this->assertFalse( $this->getFile()->exists() );
	}

	public function testFileThatIsTooBigIsLeftOut(): void {
		$result = $this->import( base64_decode( self::PNG ), [ 'size' => 5000 ] );

		$this->assertSame( 0, $result->filesAdded );
		$this->assertSame( 1, $result->filesSkipped );
	}

	public function testFileThatIsNotAnImageIsLeftOut(): void {
		$result = $this->import( 'not an image', [] );

		$this->assertSame( 0, $result->filesAdded );
		$this->assertSame( 1, $result->filesSkipped );
	}
}
