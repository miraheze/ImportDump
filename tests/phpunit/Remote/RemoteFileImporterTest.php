<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\FileRepo\File\LocalFile;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Remote\RemoteCheckResult;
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
use function strlen;
use const NS_FILE;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteFileImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteFileReader
 * @covers \Miraheze\RequestImport\Remote\RemoteFileVerifier
 * @covers \Miraheze\RequestImport\Remote\RemoteFileChecker
 * @covers \Miraheze\RequestImport\Remote\RemoteFileVersionHeader
 * @covers \Miraheze\RequestImport\Remote\RemoteVerifier
 */
class RemoteFileImporterTest extends MediaWikiIntegrationTestCase {

	/** @var list<array{int, int}> How far the import said it was after each file. */
	private array $progress = [];

	/** The name of the file, which differs per test as the stored files outlast the database of a test. */
	private string $fileName = '';

	/** @var array<string, string> What addresses answer with in place of what they do, by what they start with. */
	private array $overrides = [];

	/** @var array<string, mixed> The options of the import. */
	private array $options = [];

	private const string API = 'https://example.org/w/api.php';
	private const string QUERY = self::API . '?action=query&format=json&formatversion=2';
	private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGA'
		. 'hKmMIQAAAABJRU5ErkJggg==';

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

		$this->setService( 'RequestImport.RemoteFetcher', new FakeRemoteFetcher( $this->overrides + [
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

		$remote = new RemoteRequest(
			0,
			self::API,
			'Example',
			'',
			'',
			0,
			0,
			1,
			RemoteImportOptions::fromArray( $this->options ),
			[]
		);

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
	,
			null
		);
	}

	private function getFile(): LocalFile {
		$file = $this->getServiceContainer()->getRepoGroup()->getLocalRepo()
			->newFile( Title::makeTitle( NS_FILE, $this->fileName ) );

		$this->assertInstanceOf( LocalFile::class, $file );
		return $file;
	}

	/** @param list<array<string, mixed>> $versions What the wiki says of each version of the file. */
	private function useVersions( array $versions ): void {
		$this->overrides = [
			self::QUERY . '&generator=allimages' => json_encode( [ 'query' => [ 'pages' => [ [
				'pageid' => 9,
				'ns' => 6,
				'title' => "File:{$this->fileName}",
				'imageinfo' => $versions,
			] ] ] ] ),
		];
	}

	/** @return array<string, mixed> What the wiki says of the version of the file that is uploaded. */
	private function newVersion( string $sha1, int $size ): array {
		return [ 'timestamp' => '2020-01-02T03:04:05Z', 'sha1' => $sha1, 'size' => $size ];
	}

	private function getFileCheck( RemoteImportResult $result ): RemoteCheckResult {
		foreach ( $result->verification->checks as $check ) {
			if ( $check->name === 'File versions' ) {
				return $check;
			}
		}

		$this->fail( 'The import did not compare the files' );
	}

	public function testFilesAreComparedAfterTheImport(): void {
		$body = base64_decode( self::PNG );
		$this->useVersions( [ $this->newVersion( sha1( $body ), strlen( $body ) ) ] );

		$check = $this->getFileCheck( $this->import( $body, [] ) );

		$this->assertSame( 1, $check->checked );
		$this->assertSame( 0, $check->problems );
		$this->assertSame( '', $check->error );
	}

	public function testOlderVersionThatIsNotHereIsToldOf(): void {
		$body = base64_decode( self::PNG );
		$this->useVersions( [
			$this->newVersion( sha1( $body ), strlen( $body ) ),
			[
				'timestamp' => '2019-01-01T00:00:00Z',
				'sha1' => sha1( 'old' ),
				'size' => 3,
				'archivename' => 'x!a.png',
			],
		] );

		$check = $this->getFileCheck( $this->import( $body, [] ) );

		$this->assertSame( 2, $check->checked );
		$this->assertSame( 1, $check->problems );
		$this->assertStringContainsString( 'has no older version from 2019-01-01T00:00:00Z', $check->examples[0] );
	}

	public function testFileWithAnotherHashIsToldOf(): void {
		$body = base64_decode( self::PNG );
		$this->useVersions( [ $this->newVersion( sha1( 'other' ), strlen( $body ) ) ] );

		$check = $this->getFileCheck( $this->import( $body, [] ) );

		$this->assertSame( 1, $check->problems );
		$this->assertStringContainsString( 'has a different file in its version', $check->examples[0] );
	}

	public function testFileWithAnotherSizeIsToldOf(): void {
		$body = base64_decode( self::PNG );
		$this->useVersions( [ $this->newVersion( sha1( $body ), 999 ) ] );

		$check = $this->getFileCheck( $this->import( $body, [] ) );

		$this->assertSame( 1, $check->problems );
		$this->assertStringContainsString( 'has a different size in its version', $check->examples[0] );
	}

	public function testFilesThatAreNotInTheListOfPagesAreNeitherUploadedNorCompared(): void {
		$body = base64_decode( self::PNG );
		$this->useVersions( [ $this->newVersion( sha1( $body ), strlen( $body ) ) ] );
		$this->overrides[self::QUERY . '&prop=info&pageids=3'] = json_encode( [ 'query' => [ 'pages' => [
			[ 'pageid' => 3, 'ns' => 0, 'title' => 'Not a file' ],
		] ] ] );
		$this->options = [ 'pageids' => '3' ];

		$result = $this->import( $body, [] );

		$this->assertSame( 0, $result->filesAdded );
		$this->assertFalse( $this->getFile()->exists() );
		$this->assertSame( 0, $this->getFileCheck( $result )->checked );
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
