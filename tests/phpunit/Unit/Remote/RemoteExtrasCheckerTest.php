<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use Generator;
use MediaWiki\Title\Title;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteAbuseFilter;
use Miraheze\RequestImport\Remote\RemoteAbuseFilterReader;
use Miraheze\RequestImport\Remote\RemoteExtrasChecker;
use Miraheze\RequestImport\Remote\RemoteFetcher;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteIdType;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteInterwiki;
use Miraheze\RequestImport\Remote\RemoteInterwikiReader;
use Miraheze\RequestImport\Remote\RemoteInterwikiWriter;
use Miraheze\RequestImport\Remote\RemoteLogEntry;
use Miraheze\RequestImport\Remote\RemoteLogReader;
use Miraheze\RequestImport\Remote\RemoteProtection;
use Miraheze\RequestImport\Remote\RemoteProtectionReader;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Remote\RemoteRevisionReader;
use Miraheze\RequestImport\Remote\RemoteSyncKind;
use Miraheze\RequestImport\Remote\RemoteSyncState;
use Miraheze\RequestImport\Remote\RemoteTimeLimitReached;
use Miraheze\RequestImport\Remote\RemoteTitleMapper;
use Miraheze\RequestImport\Remote\RemoteWikiInfo;
use Wikimedia\Rdbms\IConnectionProvider;

/**
 * Only what can be compared without a database is here, and the rest is done by the tests of an import.
 *
 * @covers \Miraheze\RequestImport\Remote\RemoteExtrasChecker
 */
class RemoteExtrasCheckerTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	private RemoteAbuseFilterReader $abuseFilterReader;

	private RemoteIdMap $idMap;

	private RemoteInterwikiReader $interwikiReader;

	private RemoteInterwikiWriter $interwikiWriter;

	private RemoteLogReader $logReader;

	private RemoteProtectionReader $protectionReader;

	private RemoteRevisionReader $revisionReader;

	private RemoteSyncState $syncState;

	private RemoteTitleMapper $titleMapper;

	protected function setUp(): void {
		parent::setUp();

		$this->abuseFilterReader = $this->createMock( RemoteAbuseFilterReader::class );
		$this->idMap = $this->createMock( RemoteIdMap::class );
		$this->interwikiReader = $this->createMock( RemoteInterwikiReader::class );
		$this->interwikiWriter = $this->createMock( RemoteInterwikiWriter::class );
		$this->logReader = $this->createMock( RemoteLogReader::class );
		$this->protectionReader = $this->createMock( RemoteProtectionReader::class );
		$this->revisionReader = $this->createMock( RemoteRevisionReader::class );
		$this->syncState = $this->createMock( RemoteSyncState::class );
		$this->titleMapper = $this->createMock( RemoteTitleMapper::class );
	}

	private function newChecker( bool $hasAbuseFilter ): RemoteExtrasChecker {
		return new RemoteExtrasChecker(
			$this->createMock( IConnectionProvider::class ),
			$this->abuseFilterReader,
			$this->idMap,
			$this->interwikiReader,
			$this->interwikiWriter,
			$this->logReader,
			$this->protectionReader,
			$this->revisionReader,
			$this->syncState,
			$this->titleMapper,
			$hasAbuseFilter
		);
	}

	/** @param array<string, mixed> $options */
	private function newRemote( array $options ): RemoteRequest {
		return new RemoteRequest(
			0,
			self::API,
			'Example',
			'',
			'',
			0,
			0,
			0,
			RemoteImportOptions::fromArray( $options ),
			[]
		);
	}

	/**
	 * @param list<int> $namespaces
	 * @param list<string> $extensions
	 */
	private function newInfo( array $namespaces, array $extensions ): RemoteWikiInfo {
		$list = [];
		foreach ( $namespaces as $id ) {
			$list[$id] = [ 'name' => "Namespace $id", 'canonical' => "Namespace $id", 'content' => $id === 0 ];
		}

		return new RemoteWikiInfo(
			self::API,
			'Example',
			'MediaWiki 1.43.0',
			'en',
			'',
			'',
			0,
			0,
			0,
			$list,
			$extensions
		);
	}

	/**
	 * @template T
	 * @param list<T> $batches
	 * @return Generator<int, T>
	 */
	private function yieldAll( array $batches ): Generator {
		yield from $batches;
	}

	private function newEntry( int $id, string $type, string $title, string $timestamp ): RemoteLogEntry {
		return new RemoteLogEntry( $id, $type, $type, 0, $title, $timestamp, 'User', '', [], [], 0, null );
	}

	/**
	 * @param array<int, int> $archived The deleted edits that are here, by the ID on the imported wiki.
	 * @param array<int, int> $kept The edits of pages that exist that are here, by the ID on the imported wiki.
	 */
	private function knowEdits( array $archived, array $kept ): void {
		$this->idMap->method( 'getMany' )->willReturnCallback(
			/**
			 * @param string $source @phan-unused-param
			 * @param string $target @phan-unused-param
			 */
			static fn ( string $source, string $target, RemoteIdType $type ): array => match ( $type ) {
				RemoteIdType::Archive => $archived,
				RemoteIdType::Revision => $kept,
				default => [],
			}
		);
	}

	public function testDeletedEditsThatThisWikiLacksAreCounted(): void {
		$this->revisionReader->method( 'readDeletedHeaders' )->willReturn( $this->yieldAll( [ [
			[ 'id' => 1, 'pageId' => 5, 'title' => 'A', 'timestamp' => '2020-01-01T00:00:00Z', 'sha1' => '' ],
			[ 'id' => 2, 'pageId' => 5, 'title' => 'A', 'timestamp' => '2020-01-02T00:00:00Z', 'sha1' => '' ],
			[ 'id' => 3, 'pageId' => 6, 'title' => 'B', 'timestamp' => '2020-01-03T00:00:00Z', 'sha1' => '' ],
		] ] ) );
		$this->knowEdits( [ 1 => 10 ], [ 2 => 20 ] );

		$check = $this->newChecker( false )->checkDeletedEdits(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'deleted' => true ] ),
			'targetwiki'
		);

		$this->assertSame( 'Deleted edits', $check->name );
		$this->assertSame( 3, $check->checked );
		$this->assertSame( 1, $check->problems );
		$this->assertSame( [ 'Deleted edit 3 is not on this wiki' ], $check->examples );
		$this->assertSame( '', $check->error );
	}

	public function testPagesForCommentsAreLeftOutOfTheDeletedEditsWhenAskedFor(): void {
		$this->revisionReader->method( 'readDeletedHeaders' )->willReturn( $this->yieldAll( [ [
			[ 'id' => 1, 'pageId' => 5, 'title' => 'A/@comment-1-2', 'timestamp' => '', 'sha1' => '' ],
			[ 'id' => 2, 'pageId' => 6, 'title' => 'B', 'timestamp' => '', 'sha1' => '' ],
		] ] ) );
		$this->knowEdits( [], [ 2 => 20 ] );

		$check = $this->newChecker( false )->checkDeletedEdits(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'deleted' => true, 'skipcomments' => true ] ),
			'targetwiki'
		);

		$this->assertSame( 1, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	public function testLogLinesAreComparedAndTheTimeReachedIsKept(): void {
		$this->logReader->expects( $this->once() )->method( 'read' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( $this->anything(), self::API, null, null )
			->willReturn( $this->yieldAll( [ [ 'entries' => [
				$this->newEntry( 1, 'move', 'A', '2020-02-01T00:00:00Z' ),
				$this->newEntry( 2, 'move', 'B', '2020-02-03T00:00:00Z' ),
				$this->newEntry( 3, 'move', 'Cannot be made', '2020-02-02T00:00:00Z' ),
				$this->newEntry( 4, 'newusers', '', '2020-02-02T00:00:00Z' ),
			], 'skipped' => 0 ] ] ) );

		$this->titleMapper->method( 'map' )->willReturnCallback(
			/** @param int $namespace @phan-unused-param */
			fn ( int $namespace, string $title ): ?Title => $title === 'Cannot be made' ?
				null :
				$this->createMock( Title::class )
		);

		// The line of a user has no page, and the line of a page that cannot be made is not looked for.
		$this->idMap->method( 'getMany' )->willReturnCallback(
			/**
			 * @param string $source @phan-unused-param
			 * @param string $target @phan-unused-param
			 */
			static fn ( string $source, string $target, RemoteIdType $type ): array =>
				$type === RemoteIdType::Log ? [ 1 => 10, 4 => 40 ] : []
		);

		// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
		$this->syncState->method( 'get' )->with( self::API, 'targetwiki', RemoteSyncKind::LogCheck )
			->willReturn( null );
		$this->syncState->expects( $this->once() )->method( 'set' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( self::API, 'targetwiki', RemoteSyncKind::LogCheck, '20200203000000' );

		$check = $this->newChecker( false )->checkLogs(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'logs' => true ] ),
			'targetwiki',
			null
		);

		$this->assertSame( 'Log lines', $check->name );
		$this->assertSame( 3, $check->checked );
		$this->assertSame( 1, $check->problems );
		$this->assertSame( [ 'Log line 2 (move/move) is not on this wiki' ], $check->examples );
	}

	public function testOnlyTheLogLinesOfTheTypesThatWereAskedForAreCompared(): void {
		$this->logReader->method( 'read' )->willReturn( $this->yieldAll( [ [ 'entries' => [
			$this->newEntry( 1, 'move', '', '2020-02-01T00:00:00Z' ),
			$this->newEntry( 2, 'delete', '', '2020-02-02T00:00:00Z' ),
			$this->newEntry( 3, 'block', '', '2020-02-03T00:00:00Z' ),
		], 'skipped' => 0 ] ] ) );

		$this->idMap->method( 'getMany' )->willReturn( [ 1 => 10 ] );

		$check = $this->newChecker( false )->checkLogs(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'logs' => true, 'logtypes' => 'move|delete' ] ),
			'targetwiki',
			null
		);

		$this->assertSame( 2, $check->checked );
		$this->assertSame( 1, $check->problems );
		$this->assertSame( [ 'Log line 2 (delete/delete) is not on this wiki' ], $check->examples );
	}

	public function testOneTypeOfLogLinesIsAskedForFromTheWiki(): void {
		$this->logReader->expects( $this->once() )->method( 'read' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( $this->anything(), self::API, 'move', null )
			->willReturn( $this->yieldAll( [] ) );

		$check = $this->newChecker( false )->checkLogs(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'logs' => true, 'logtypes' => 'move' ] ),
			'targetwiki',
			null
		);

		$this->assertSame( 0, $check->checked );
	}

	public function testLogLinesAreReadFromADayBeforeWhereTheCheckReachedBefore(): void {
		$this->syncState->method( 'get' )->willReturn( '20200102000000' );
		$this->logReader->expects( $this->once() )->method( 'read' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( $this->anything(), self::API, null, '2020-01-01T00:00:00Z' )
			->willReturn( $this->yieldAll( [] ) );

		$this->newChecker( false )->checkLogs(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'logs' => true ] ),
			'targetwiki',
			null
		);
	}

	public function testLogCheckStopsWhenTheTimeIsUsedAfterKeepingWhereItReached(): void {
		$this->logReader->method( 'read' )->willReturn( $this->yieldAll( [
			[ 'entries' => [ $this->newEntry( 1, 'move', '', '2020-02-01T00:00:00Z' ) ], 'skipped' => 0 ],
			[ 'entries' => [ $this->newEntry( 2, 'move', '', '2020-02-02T00:00:00Z' ) ], 'skipped' => 0 ],
		] ) );
		$this->idMap->method( 'getMany' )->willReturn( [ 1 => 10, 2 => 20 ] );
		$this->syncState->expects( $this->once() )->method( 'set' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( self::API, 'targetwiki', RemoteSyncKind::LogCheck, '20200201000000' );

		$this->expectException( RemoteTimeLimitReached::class );

		$this->newChecker( false )->checkLogs(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'logs' => true ] ),
			'targetwiki',
			static fn (): bool => true
		);
	}

	public function testPagesAreOnlyReadForTheNamespacesThatWereAskedForAndThatAreOfPages(): void {
		$this->protectionReader->expects( $this->once() )->method( 'readPages' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( $this->anything(), self::API, 0 )
			->willReturn( $this->yieldAll( [] ) );
		$this->protectionReader->expects( $this->once() )->method( 'readTitles' )
			->willReturn( $this->yieldAll( [] ) );

		$check = $this->newChecker( false )->checkProtections(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ -2, -1, 0, 1 ], [] ),
			$this->newRemote( [ 'protections' => true, 'namespaces' => '0' ] )
		);

		$this->assertSame( 'Protections', $check->name );
		$this->assertSame( 0, $check->checked );
	}

	public function testEveryNamespaceOfPagesIsReadWhenNoneWasAskedFor(): void {
		$this->protectionReader->expects( $this->exactly( 2 ) )->method( 'readPages' )
			->willReturnCallback( fn (): Generator => $this->yieldAll( [] ) );
		$this->protectionReader->method( 'readTitles' )->willReturn( $this->yieldAll( [] ) );

		$this->newChecker( false )->checkProtections(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ -1, 0, 1 ], [] ),
			$this->newRemote( [ 'protections' => true ] )
		);
	}

	public function testProtectionOfAPageThatCannotBeMadeIsNotCompared(): void {
		$protection = new RemoteProtection(
			0,
			'Cannot be made',
			true,
			[ 'edit' => [ 'level' => 'sysop', 'expiry' => 'infinity' ] ],
			false,
			'',
			'',
			0
		);

		$this->protectionReader->method( 'readPages' )->willReturn(
			$this->yieldAll( [ [ 'protections' => [ $protection ], 'skipped' => 0 ] ] )
		);
		$this->protectionReader->method( 'readTitles' )->willReturn( $this->yieldAll( [] ) );
		$this->titleMapper->method( 'map' )->willReturn( null );

		$check = $this->newChecker( false )->checkProtections(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'protections' => true ] )
		);

		$this->assertSame( 0, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	public function testInterwikiPrefixesThatAreNotOfLanguagesAreNotLookedForWhenOnlyThoseAreAskedFor(): void {
		$this->interwikiReader->method( 'read' )->willReturn( [ 'interwikis' => [
			new RemoteInterwiki( 'Valid', 'https://a.example.org/wiki/$1', '', false ),
		], 'skipped' => 0 ] );
		$this->interwikiWriter->method( 'isValid' )->willReturn( true );

		$check = $this->newChecker( false )->checkInterwiki(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'interwiki' => true, 'interlanguage' => true ] )
		);

		$this->assertSame( 'Interwiki', $check->name );
		$this->assertSame( 0, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	public function testNoInterwikiPrefixIsLookedForWhenNoneCanBeKept(): void {
		$this->interwikiReader->method( 'read' )->willReturn( [ 'interwikis' => [
			new RemoteInterwiki( 'invalid', 'not an address', '', false ),
		], 'skipped' => 0 ] );
		$this->interwikiWriter->method( 'isValid' )->willReturn( false );

		$check = $this->newChecker( false )->checkInterwiki(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [] ),
			$this->newRemote( [ 'interwiki' => true ] )
		);

		$this->assertSame( 0, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	private function newFilter( int $id ): RemoteAbuseFilter {
		return new RemoteAbuseFilter( $id, "Filter $id", 'true', '', [ 'warn' ], false, false );
	}

	public function testAbuseFiltersAreNotComparedWithoutTheExtensionHere(): void {
		$this->abuseFilterReader->expects( $this->never() )->method( 'read' );

		$check = $this->newChecker( false )->checkAbuseFilters(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [ 'Abuse Filter' ] ),
			$this->newRemote( [ 'abusefilters' => true ] ),
			'targetwiki'
		);

		$this->assertNull( $check );
	}

	public function testAbuseFiltersAreNotComparedWithoutTheExtensionOnTheImportedWiki(): void {
		$this->abuseFilterReader->expects( $this->never() )->method( 'read' );

		$check = $this->newChecker( true )->checkAbuseFilters(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [ 'Cite' ] ),
			$this->newRemote( [ 'abusefilters' => true ] ),
			'targetwiki'
		);

		$this->assertNull( $check );
	}

	public function testAbuseFiltersThatThisWikiLacksAreCounted(): void {
		$this->abuseFilterReader->method( 'read' )->willReturn(
			$this->yieldAll( [ [ 'filters' => [ $this->newFilter( 1 ), $this->newFilter( 2 ) ], 'skipped' => 0 ] ] )
		);
		$this->idMap->method( 'getMany' )->willReturnCallback(
			/**
			 * @param string $source @phan-unused-param
			 * @param string $target @phan-unused-param
			 */
			static fn ( string $source, string $target, RemoteIdType $type ): array =>
				$type === RemoteIdType::AbuseFilter ? [ 1 => 5 ] : []
		);

		$check = $this->newChecker( true )->checkAbuseFilters(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [ 'Abuse Filter' ] ),
			$this->newRemote( [ 'abusefilters' => true ] ),
			'targetwiki'
		);

		$this->assertNotNull( $check );
		$this->assertSame( 'Abuse filters', $check->name );
		$this->assertSame( 2, $check->checked );
		$this->assertSame( 1, $check->problems );
		$this->assertSame( [ 'Abuse filter 2 is not on this wiki' ], $check->examples );
	}

	public function testOnlyTheFirstFewDifferencesAreKept(): void {
		$filters = [];
		for ( $id = 1; $id <= 25; $id++ ) {
			$filters[] = $this->newFilter( $id );
		}

		$this->abuseFilterReader->method( 'read' )->willReturn(
			$this->yieldAll( [ [ 'filters' => $filters, 'skipped' => 0 ] ] )
		);
		$this->idMap->method( 'getMany' )->willReturn( [] );

		$check = $this->newChecker( true )->checkAbuseFilters(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo( [ 0 ], [ 'Abuse Filter' ] ),
			$this->newRemote( [ 'abusefilters' => true ] ),
			'targetwiki'
		);

		$this->assertNotNull( $check );
		$this->assertSame( 25, $check->problems );
		$this->assertCount( 20, $check->examples );
	}
}
