<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteDeletedFile;
use Miraheze\RequestImport\Remote\RemoteFileReader;
use Miraheze\RequestImport\Remote\RemoteFileVersion;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use function array_column;
use function array_map;
use function http_build_query;
use function iterator_to_array;
use function json_encode;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteFileReader
 */
class RemoteFileReaderTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	/** @param array<string, string|int> $params */
	private function getUrl( array $params ): string {
		$defaults = [ 'action' => 'query', 'format' => 'json', 'formatversion' => 2 ];
		return self::API . '?' . http_build_query( $defaults + $params );
	}

	/** @return array<string, mixed> */
	private function newInfo( string $timestamp, string $url ): array {
		return [ 'timestamp' => $timestamp, 'user' => 'Uploader', 'url' => $url, 'size' => 1 ];
	}

	public function testNamesAreReadUntilNothingContinues(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( [
				'list' => 'allimages',
				'ailimit' => 500,
				'aisort' => 'timestamp',
				'aidir' => 'ascending',
				'aicontinue' => 'B.png',
				'continue' => '-||',
			] ) => json_encode( [ 'query' => [ 'allimages' => [ [ 'name' => 'C.png' ] ] ] ] ),
			$this->getUrl( [
				'list' => 'allimages',
				'ailimit' => 500,
				'aisort' => 'timestamp',
				'aidir' => 'ascending',
			] ) => json_encode( [
				'continue' => [ 'aicontinue' => 'B.png', 'continue' => '-||' ],
				'query' => [ 'allimages' => [ [ 'name' => 'A.png' ], [ 'name' => 'B.png' ] ] ],
			] ),
		] );

		$reader = new RemoteFileReader( new RemoteWikiClient( $fetcher ) );

		$this->assertSame(
			[ 'A.png', 'B.png', 'C.png' ],
			iterator_to_array( $reader->listNames( $fetcher, self::API, null ), false )
		);
	}

	public function testOnlyFilesFromTheGivenTimeAreAskedFor(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( [
				'list' => 'allimages',
				'ailimit' => 500,
				'aisort' => 'timestamp',
				'aidir' => 'ascending',
				'aistart' => '2020-01-01T00:00:00Z',
			] ) => json_encode( [ 'query' => [ 'allimages' => [ [ 'name' => 'New.png' ] ] ] ] ),
		] );

		$reader = new RemoteFileReader( new RemoteWikiClient( $fetcher ) );

		$this->assertSame(
			[ 'New.png' ],
			iterator_to_array( $reader->listNames( $fetcher, self::API, '2020-01-01T00:00:00Z' ), false )
		);
	}

	public function testVersionsAreGivenOldestFirst(): void {
		$base = [
			'prop' => 'imageinfo',
			'titles' => 'File:A.png',
			'iilimit' => 500,
			'iiprop' => 'timestamp|user|comment|url|size|sha1|mime|mediatype',
		];
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( $base + [ 'iicontinue' => '2019', 'continue' => '||' ] ) => json_encode( [
				'query' => [ 'pages' => [ [ 'imageinfo' => [
					$this->newInfo( '2019-01-01T00:00:00Z', 'https://f/old' ),
				] ] ] ],
			] ),
			$this->getUrl( $base ) => json_encode( [
				'continue' => [ 'iicontinue' => '2019', 'continue' => '||' ],
				'query' => [ 'pages' => [ [ 'imageinfo' => [
					$this->newInfo( '2021-01-01T00:00:00Z', 'https://f/new' ),
					$this->newInfo( '2020-01-01T00:00:00Z', 'https://f/mid' ),
				] ] ] ],
			] ),
		] );

		$result = new RemoteFileReader( new RemoteWikiClient( $fetcher ) )
			->getVersions( $fetcher, self::API, 'File', 'A.png' );

		$this->assertSame( [ 'https://f/old', 'https://f/mid', 'https://f/new' ], array_column( array_map(
			static fn ( RemoteFileVersion $version ): array => [ 'url' => $version->url ],
			$result['versions']
		), 'url' ) );
		$this->assertSame( 0, $result['skipped'] );
	}

	public function testHiddenVersionsAreCounted(): void {
		$hidden = $this->newInfo( '2020-01-01T00:00:00Z', 'https://f/hidden' );
		$hidden['filehidden'] = true;

		$fetcher = new FakeRemoteFetcher( [
			self::API => json_encode( [
				'query' => [ 'pages' => [ [ 'imageinfo' => [
					$hidden,
					$this->newInfo( '2021-01-01T00:00:00Z', 'https://f/new' ),
				] ] ] ],
			] ),
		] );

		$result = new RemoteFileReader( new RemoteWikiClient( $fetcher ) )
			->getVersions( $fetcher, self::API, 'File', 'A.png' );

		$this->assertCount( 1, $result['versions'] );
		$this->assertSame( 1, $result['skipped'] );
	}

	public function testFilesAreFoundByThePageIdsOfTheirPages(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( [ 'prop' => 'info', 'pageids' => '5|6|7' ] ) => json_encode( [ 'query' => [ 'pages' => [
				[ 'pageid' => 5, 'ns' => 6, 'title' => 'File:A.png' ],
				[ 'pageid' => 6, 'ns' => 0, 'title' => 'Not a file' ],
				[ 'pageid' => 7, 'ns' => 6, 'title' => 'Datei:B c.png' ],
			] ] ] ),
		] );

		$reader = new RemoteFileReader( new RemoteWikiClient( $fetcher ) );

		$this->assertSame(
			[ 'A.png', 'B c.png' ],
			iterator_to_array( $reader->listNamesByPageIds( $fetcher, self::API, [ 5, 6, 7 ] ), false )
		);
	}

	public function testEveryVersionIsReadWithoutTheFileAndOlderOnesAreTold(): void {
		$order = [ 'gaisort' => 'timestamp', 'gaidir' => 'ascending' ];
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( [
				'generator' => 'allimages',
				'gailimit' => 500,
				'prop' => 'imageinfo',
				'iiprop' => 'timestamp|sha1|size|archivename',
				'iilimit' => 'max',
			] + $order + [ 'gaistart' => '2020-01-01T00:00:00Z' ] ) => json_encode( [ 'query' => [ 'pages' => [ [
				'pageid' => 5,
				'ns' => 6,
				'title' => 'File:A.png',
				'imageinfo' => [
					[ 'timestamp' => '2021-01-01T00:00:00Z', 'sha1' => 'bb', 'size' => 20 ],
					[
						'timestamp' => '2020-01-01T00:00:00Z',
						'sha1' => 'aa',
						'size' => 10,
						'archivename' => 'x!A.png',
					],
					[ 'timestamp' => '2019-01-01T00:00:00Z', 'filemissing' => true ],
				],
			] ] ] ] ),
		] );

		$reader = new RemoteFileReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array(
			$reader->readVersionHeaders( $fetcher, self::API, '2020-01-01T00:00:00Z' ),
			false
		);

		$current = [ 'name' => 'A.png', 'pageId' => 5, 'timestamp' => '2021-01-01T00:00:00Z' ];
		$old = [ 'name' => 'A.png', 'pageId' => 5, 'timestamp' => '2020-01-01T00:00:00Z' ];
		$this->assertSame( [ [
			$current + [ 'sha1' => 'bb', 'size' => 20, 'old' => false ],
			$old + [ 'sha1' => 'aa', 'size' => 10, 'old' => true ],
		] ], $batches );
	}

	public function testDeletedVersionsAreReadAndThoseThatCannotBeSeenAreCounted(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( [
				'list' => 'filearchive',
				'falimit' => 500,
				'faprop' => 'sha1|timestamp|user|size|dimensions|description|mime|mediatype|bitdepth',
			] ) => json_encode( [ 'query' => [ 'filearchive' => [
				[ 'name' => 'Gone.png', 'timestamp' => '2020-01-01T00:00:00Z', 'size' => 5, 'sha1' => 'aa' ],
				[
					'name' => 'Hidden.png',
					'timestamp' => '2020-01-01T00:00:00Z',
					'size' => 5,
					'sha1' => 'bb',
					'filehidden' => true,
				],
			] ] ] ),
		] );

		$reader = new RemoteFileReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->readDeleted( $fetcher, self::API ), false );

		$this->assertCount( 1, $batches );
		$this->assertSame( 1, $batches[0]['skipped'] );
		$this->assertSame(
			[ 'Gone.png' ],
			array_map( static fn ( RemoteDeletedFile $file ): string => $file->name, $batches[0]['files'] )
		);
	}
}
