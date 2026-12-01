<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteLogEntry;
use Miraheze\RequestImport\Remote\RemoteLogReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use function http_build_query;
use function iterator_to_array;
use function json_encode;
use function str_replace;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteLogReader
 */
class RemoteLogReaderTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	private function getUrl( int $limit, ?string $continue ): string {
		$params = [
			'action' => 'query',
			'format' => 'json',
			'formatversion' => 2,
			'list' => 'logevents',
			'ledir' => 'newer',
			'lelimit' => $limit,
			'leprop' => 'ids|title|type|user|timestamp|comment|details|tags',
			'letype' => 'move',
		];

		if ( $continue !== null ) {
			$params['lecontinue'] = $continue;
		}

		return self::API . '?' . http_build_query( $params );
	}

	/** @return array<string, mixed> */
	private function newEvent( int $id ): array {
		return [
			'logid' => $id,
			'ns' => 0,
			'title' => 'Page',
			'type' => 'move',
			'action' => 'move',
			'user' => 'Mover',
			'timestamp' => '2020-01-01T00:00:00Z',
		];
	}

	/** @return list<array{entries: list<RemoteLogEntry>, skipped: int}> */
	private function read( FakeRemoteFetcher $fetcher ): array {
		$reader = new RemoteLogReader( new RemoteWikiClient( $fetcher ) );
		return iterator_to_array( $reader->read( $fetcher, self::API, 'move', null ), false );
	}

	public function testOnlyLinesFromTheGivenTimeAreAskedFor(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 500, null ) . '&lestart=2020-01-01T00%3A00%3A00Z' => json_encode( [
				'query' => [ 'logevents' => [ $this->newEvent( 1 ) ] ],
			] ),
		] );

		$reader = new RemoteLogReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->read( $fetcher, self::API, 'move', '2020-01-01T00:00:00Z' ), false );

		$this->assertCount( 1, $batches );
	}

	public function testAnswersAreReadUntilNothingContinues(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 500, '2020|2' ) => json_encode( [ 'query' => [ 'logevents' => [ $this->newEvent( 3 ) ] ] ] ),
			$this->getUrl( 500, null ) => json_encode( [
				'continue' => [ 'lecontinue' => '2020|2' ],
				'query' => [ 'logevents' => [ $this->newEvent( 1 ), $this->newEvent( 2 ) ] ],
			] ),
		] );

		$batches = $this->read( $fetcher );

		$this->assertCount( 2, $batches );
		$this->assertCount( 2, $batches[0]['entries'] );
		$this->assertSame( 3, $batches[1]['entries'][0]->id );
	}

	public function testAllTypesAreReadWithoutOne(): void {
		$url = str_replace( '&letype=move', '', $this->getUrl( 500, null ) );
		$fetcher = new FakeRemoteFetcher( [
			$url => json_encode( [ 'query' => [ 'logevents' => [ $this->newEvent( 1 ) ] ] ] ),
		] );

		$reader = new RemoteLogReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->read( $fetcher, self::API, null, null ), false );

		$this->assertCount( 1, $batches[0]['entries'] );
	}

	public function testLinesThatCannotBeReadAreCounted(): void {
		$hidden = $this->newEvent( 2 );
		unset( $hidden['timestamp'] );

		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 500, null ) => json_encode( [
				'query' => [ 'logevents' => [ $this->newEvent( 1 ), $hidden ] ],
			] ),
		] );

		$batches = $this->read( $fetcher );

		$this->assertSame( 1, $batches[0]['skipped'] );
		$this->assertCount( 1, $batches[0]['entries'] );
	}

	public function testSmallerAnswersAreAskedForWhenABigOneFails(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 500, null ) => new RemoteWikiException( PreflightProblemKind::BadResponse, 'too big' ),
			$this->getUrl( 250, null ) => json_encode( [ 'query' => [ 'logevents' => [ $this->newEvent( 1 ) ] ] ] ),
		] );

		$this->assertCount( 1, $this->read( $fetcher ) );
	}
}
