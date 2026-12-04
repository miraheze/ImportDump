<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteRevision;
use Miraheze\RequestImport\Remote\RemoteRevisionReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use function array_map;
use function http_build_query;
use function iterator_to_array;
use function json_encode;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteRevisionReader
 */
class RemoteRevisionReaderTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	private function getUrl( int|string $limit, ?string $continue ): string {
		$params = [
			'action' => 'query',
			'format' => 'json',
			'formatversion' => 2,
			'list' => 'allrevisions',
			'arvdir' => 'newer',
			'arvlimit' => $limit,
			'arvprop' => 'ids|flags|timestamp|user|comment|content|contentmodel|sha1|tags',
			'arvslots' => '*',
		];

		if ( $continue !== null ) {
			$params['arvcontinue'] = $continue;
		}

		return self::API . '?' . http_build_query( $params );
	}

	/**
	 * @param int $pageId
	 * @param list<int> $revisionIds
	 * @return array<string, mixed>
	 */
	private function newPage( int $pageId, array $revisionIds ): array {
		$revisions = [];
		foreach ( $revisionIds as $id ) {
			$revisions[] = [
				'revid' => $id,
				'timestamp' => '2020-01-01T00:00:00Z',
				'user' => 'Writer',
				'slots' => [ 'main' => [ 'contentmodel' => 'wikitext', 'content' => "Text $id" ] ],
			];
		}

		return [ 'pageid' => $pageId, 'ns' => 0, 'title' => "Page $pageId", 'revisions' => $revisions ];
	}

	/** @return list<array{revisions: list<RemoteRevision>, skipped: int}> */
	private function read( FakeRemoteFetcher $fetcher ): array {
		$reader = new RemoteRevisionReader( new RemoteWikiClient( $fetcher ) );
		return iterator_to_array( $reader->read( $fetcher, self::API, null, [] ), false );
	}

	public function testEditsOfOnePageAreReadFromTheirPage(): void {
		$url = self::API . '?' . http_build_query( [
			'action' => 'query',
			'format' => 'json',
			'formatversion' => 2,
			'prop' => 'revisions',
			'pageids' => 779,
			'rvdir' => 'newer',
			'rvlimit' => 'max',
			'rvprop' => 'ids|flags|timestamp|user|comment|content|contentmodel|sha1|tags',
			'rvslots' => '*',
		] );
		$fetcher = new FakeRemoteFetcher( [
			$url => json_encode( [ 'query' => [ 'pages' => [ $this->newPage( 779, [ 5, 6 ] ) ] ] ] ),
		] );

		$reader = new RemoteRevisionReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->readPage( $fetcher, self::API, 779 ), false );

		$this->assertCount( 1, $batches );
		$this->assertSame( [ 5, 6 ], array_map(
			static fn ( RemoteRevision $revision ): int => $revision->id,
			$batches[0]['revisions']
		) );
	}

	public function testDeletedEditsAreReadWithTheirOwnParameters(): void {
		$params = [
			'action' => 'query',
			'format' => 'json',
			'formatversion' => 2,
			'list' => 'alldeletedrevisions',
			'adrdir' => 'newer',
			'adrlimit' => 'max',
			'adrprop' => 'ids|flags|timestamp|user|comment|content|contentmodel|sha1|tags',
			'adrslots' => '*',
		];

		$fetcher = new FakeRemoteFetcher( [
			self::API . '?' . http_build_query( $params + [ 'adrcontinue' => 'next|1' ] ) => json_encode( [
				'query' => [ 'alldeletedrevisions' => [ $this->newPage( 2, [ 20 ] ) ] ],
			] ),
			self::API . '?' . http_build_query( $params ) => json_encode( [
				'continue' => [ 'adrcontinue' => 'next|1' ],
				'query' => [ 'alldeletedrevisions' => [ $this->newPage( 1, [ 10 ] ) ] ],
			] ),
		] );

		$reader = new RemoteRevisionReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->readDeleted( $fetcher, self::API, [] ), false );

		$this->assertCount( 2, $batches );
		$this->assertSame( 10, $batches[0]['revisions'][0]->id );
		$this->assertSame( 20, $batches[1]['revisions'][0]->id );
	}

	public function testOnlyEditsFromTheGivenTimeAreAskedFor(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 'max', null ) . '&arvstart=2020-01-01T00%3A00%3A00Z' => json_encode( [
				'query' => [ 'allrevisions' => [ $this->newPage( 1, [ 10 ] ) ] ],
			] ),
		] );

		$reader = new RemoteRevisionReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->read( $fetcher, self::API, '2020-01-01T00:00:00Z', [] ), false );

		$this->assertCount( 1, $batches );
		$this->assertSame( 10, $batches[0]['revisions'][0]->id );
	}

	public function testPermissionErrorIsReported(): void {
		$fetcher = new FakeRemoteFetcher( [
			self::API => json_encode( [ 'error' => [ 'code' => 'permissiondenied', 'info' => 'No' ] ] ),
		] );

		$reader = new RemoteRevisionReader( new RemoteWikiClient( $fetcher ) );

		try {
			$this->assertSame( [], iterator_to_array( $reader->readDeleted( $fetcher, self::API, [] ), false ) );
			$this->fail( 'The error was ignored' );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::PermissionDenied, $e->kind );
		}
	}

	public function testAnswersAreReadUntilNothingContinues(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 'max', 'next|1' ) => json_encode( [
				'query' => [ 'allrevisions' => [ $this->newPage( 3, [ 30 ] ) ] ],
			] ),
			$this->getUrl( 'max', null ) => json_encode( [
				'continue' => [ 'arvcontinue' => 'next|1' ],
				'query' => [ 'allrevisions' => [ $this->newPage( 1, [ 10, 11 ] ), $this->newPage( 2, [ 20 ] ) ] ],
			] ),
		] );

		$batches = $this->read( $fetcher );

		$this->assertCount( 2, $batches );
		$this->assertCount( 3, $batches[0]['revisions'] );
		$this->assertSame( 10, $batches[0]['revisions'][0]->id );
		$this->assertSame( 30, $batches[1]['revisions'][0]->id );
	}

	public function testEditsThatCannotBeReadAreCounted(): void {
		$hidden = $this->newPage( 1, [ 10 ] );
		unset( $hidden['revisions'][0]['revid'] );

		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 'max', null ) => json_encode( [
				'query' => [ 'allrevisions' => [ $hidden, $this->newPage( 2, [ 20 ] ) ] ],
			] ),
		] );

		$batches = $this->read( $fetcher );

		$this->assertSame( 1, $batches[0]['skipped'] );
		$this->assertCount( 1, $batches[0]['revisions'] );
	}

	public function testTheMostThatTheWikiAllowsIsAskedForFirst(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 'max', null ) => json_encode( [
				'query' => [ 'allrevisions' => [ $this->newPage( 1, [ 10 ] ) ] ],
			] ),
		] );

		$this->assertCount( 1, $this->read( $fetcher ) );
		$this->assertCount( 1, $fetcher->requested );
	}

	public function testFiftyAreAskedForWhenTheMostIsTooBig(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 'max', null ) => new RemoteWikiException( PreflightProblemKind::BadResponse, 'too big' ),
			$this->getUrl( 50, null ) => json_encode( [
				'query' => [ 'allrevisions' => [ $this->newPage( 1, [ 10 ] ) ] ],
			] ),
		] );

		$batches = $this->read( $fetcher );

		$this->assertCount( 1, $batches );
		$this->assertSame( 10, $batches[0]['revisions'][0]->id );
	}

	public function testSmallerAnswersAreAskedForWhenABigOneFails(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 'max', null ) => new RemoteWikiException( PreflightProblemKind::BadResponse, 'too big' ),
			$this->getUrl( 50, null ) => new RemoteWikiException( PreflightProblemKind::BadResponse, 'too big' ),
			$this->getUrl( 25, null ) => json_encode( [
				'query' => [ 'allrevisions' => [ $this->newPage( 1, [ 10 ] ) ] ],
			] ),
		] );

		$batches = $this->read( $fetcher );

		$this->assertCount( 1, $batches );
		$this->assertSame( 10, $batches[0]['revisions'][0]->id );
	}

	public function testFailureOfASingleEditIsReported(): void {
		$responses = [];
		foreach ( [ 'max', 50, 25, 12, 6, 3, 1 ] as $limit ) {
			$responses[$this->getUrl( $limit, null )] = new RemoteWikiException(
				PreflightProblemKind::BadResponse,
				'broken'
			);
		}

		$this->expectException( RemoteWikiException::class );
		$this->read( new FakeRemoteFetcher( $responses ) );
	}

	public function testOtherFailuresAreNotRetried(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( 'max', null ) => new RemoteWikiException( PreflightProblemKind::RateLimited, 'slow down' ),
		] );

		try {
			$this->read( $fetcher );
		} catch ( RemoteWikiException $e ) {
			$this->assertSame( PreflightProblemKind::RateLimited, $e->kind );
			$this->assertCount( 1, $fetcher->requested );
			return;
		}

		$this->fail( 'The failure was hidden' );
	}

	/** @param array<string, string|int> $params */
	private function getQueryUrl( array $params ): string {
		$defaults = [ 'action' => 'query', 'format' => 'json', 'formatversion' => 2 ];
		return self::API . '?' . http_build_query( $defaults + $params );
	}

	public function testEditsAreReadWithoutTheirTextToBeCompared(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getQueryUrl( [
				'list' => 'allrevisions',
				'arvdir' => 'newer',
				'arvlimit' => 'max',
				'arvprop' => 'ids|timestamp|sha1',
				'arvstart' => '2020-01-01T00:00:00Z',
				'arvnamespace' => '0|2',
			] ) => json_encode( [ 'query' => [ 'allrevisions' => [ [
				'pageid' => 4,
				'title' => 'Page',
				'revisions' => [
					[ 'revid' => 10, 'timestamp' => '2020-01-02T00:00:00Z', 'sha1' => 'aa' ],
					[ 'revid' => 11, 'timestamp' => '2020-01-03T00:00:00Z', 'sha1hidden' => true ],
					[ 'timestamp' => '2020-01-04T00:00:00Z' ],
				],
			] ] ] ] ),
		] );

		$reader = new RemoteRevisionReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array(
			$reader->readHeaders( $fetcher, self::API, '2020-01-01T00:00:00Z', [ 0, 2 ] ),
			false
		);

		$this->assertSame( [ [
			[ 'id' => 10, 'pageId' => 4, 'title' => 'Page', 'timestamp' => '2020-01-02T00:00:00Z', 'sha1' => 'aa' ],
			[ 'id' => 11, 'pageId' => 4, 'title' => 'Page', 'timestamp' => '2020-01-03T00:00:00Z', 'sha1' => '' ],
		] ], $batches );
	}

	public function testEditsOfDeletedPagesAreReadWithoutTheirText(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getQueryUrl( [
				'list' => 'alldeletedrevisions',
				'adrdir' => 'newer',
				'adrlimit' => 'max',
				'adrprop' => 'ids|timestamp|sha1',
			] ) => json_encode( [ 'query' => [ 'alldeletedrevisions' => [ [
				'pageid' => 8,
				'title' => 'Gone',
				'revisions' => [ [ 'revid' => 20, 'timestamp' => '2019-01-01T00:00:00Z', 'sha1' => 'bb' ] ],
			] ] ] ] ),
		] );

		$reader = new RemoteRevisionReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->readDeletedHeaders( $fetcher, self::API, [] ), false );

		$this->assertSame( [ 20 ], array_map( static fn ( array $header ): int => $header['id'], $batches[0] ) );
	}

	public function testEditsAreReadByTheirIdsOldestFirst(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getQueryUrl( [
				'prop' => 'revisions',
				'revids' => '31|30',
				'rvprop' => 'ids|flags|timestamp|user|comment|content|contentmodel|sha1|tags',
				'rvslots' => '*',
			] ) => json_encode( [ 'query' => [ 'pages' => [
				$this->newPage( 3, [ 31 ] ),
				[
					'pageid' => 3,
					'ns' => 0,
					'title' => 'Page 3',
					'revisions' => [ [
						'revid' => 30,
						'timestamp' => '2019-12-31T00:00:00Z',
						'slots' => [ 'main' => [ 'contentmodel' => 'wikitext', 'content' => 'Before' ] ],
					] ],
				],
			] ] ] ),
		] );

		$reader = new RemoteRevisionReader( new RemoteWikiClient( $fetcher ) );
		$revisions = $reader->readByIds( $fetcher, self::API, [ 31, 30 ] );

		$this->assertSame(
			[ 30, 31 ],
			array_map( static fn ( RemoteRevision $revision ): int => $revision->id, $revisions )
		);
	}
}
