<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\Content\TextContent;
use MediaWiki\MainConfigNames;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteIdType;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteImportResult;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Remote\RemoteSyncKind;
use Miraheze\RequestImport\Remote\RemoteSyncState;
use Miraheze\RequestImport\Remote\RemoteTimeLimitReached;
use Miraheze\RequestImport\Tests\Unit\Remote\FakeRemoteFetcher;
use Wikimedia\Rdbms\IDBAccessObject;
use function http_build_query;
use function json_encode;
use const NS_MAIN;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteReplayer
 * @covers \Miraheze\RequestImport\Remote\RemoteLocalPages
 * @covers \Miraheze\RequestImport\Remote\RemotePageReader
 * @covers \Miraheze\RequestImport\Remote\RemotePageInfo
 * @covers \Miraheze\RequestImport\Remote\RemoteProtectionWriter
 * @covers \Miraheze\RequestImport\Remote\RemoteImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteRevisionWriter
 */
class RemoteReplayerTest extends MediaWikiIntegrationTestCase {

	use TempUserTestTrait;

	private const string API = 'https://example.org/w/api.php';
	private const string QUERY = self::API . '?action=query&format=json&formatversion=2';
	private const string FIRST = 'Remote import page';
	private const string SECOND = 'Remote other page';

	/** @var list<array{int, int}> How far the import said it was after each batch. */
	private array $progress = [];

	protected function setUp(): void {
		parent::setUp();

		$this->disableAutoCreateTempUser();
		$this->overrideConfigValue( MainConfigNames::VirtualDomainsMapping, [
			'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
		] );
	}

	/** @return array<string, mixed> */
	private function newRevision( int $id, string $timestamp, string $text ): array {
		return [
			'revid' => $id,
			'timestamp' => $timestamp,
			'user' => 'RemoteWriter',
			'comment' => "Edit $id",
			'sha1' => '',
			'slots' => [ 'main' => [
				'contentmodel' => 'wikitext',
				'contentformat' => 'text/x-wiki',
				'content' => $text,
			] ],
		];
	}

	/**
	 * @param int $id
	 * @param string $title
	 * @param list<array<string, mixed>> $revisions
	 * @return array<string, mixed>
	 */
	private function newPage( int $id, string $title, array $revisions ): array {
		return [ 'pageid' => $id, 'ns' => 0, 'title' => $title, 'revisions' => $revisions ];
	}

	/** @return list<array<string, mixed>> */
	private function newPages(): array {
		return [
			$this->newPage( 777, self::FIRST, [
				$this->newRevision( 900, '2020-01-01T00:00:00Z', 'First text' ),
				$this->newRevision( 901, '2020-01-02T00:00:00Z', 'Second text' ),
			] ),
			$this->newPage( 778, self::SECOND, [
				$this->newRevision( 902, '2020-01-03T00:00:00Z', 'Other text' ),
			] ),
		];
	}

	/**
	 * @param string $type
	 * @param string $action
	 * @param string $title
	 * @param array<string, mixed> $params
	 * @return array<string, mixed>
	 */
	private function newLog( string $type, string $action, string $title, array $params ): array {
		static $id = 100;

		return [
			'logid' => ++$id,
			'type' => $type,
			'action' => $action,
			'timestamp' => '2020-02-01T00:00:00Z',
			'ns' => 0,
			'title' => $title,
			'user' => 'RemoteWriter',
			'comment' => '',
			'params' => $params,
		];
	}

	/**
	 * @param string $title
	 * @param ?int $id The ID of the page, or null if it is missing.
	 * @param list<array<string, string>> $protection
	 * @return array<string, mixed>
	 */
	private function newInfo( string $title, ?int $id, array $protection ): array {
		return [ 'query' => [ 'pages' => [ $id === null ?
			[ 'ns' => 0, 'title' => $title, 'missing' => true ] :
			[ 'pageid' => $id, 'ns' => 0, 'title' => $title, 'protection' => $protection ]
		] ] ];
	}

	/**
	 * @param list<array<string, mixed>> $pages What the wiki lists as its edits.
	 * @param list<array<string, mixed>> $logs
	 * @param array<string, array<string, mixed>> $infos What the wiki says about a title, by the title.
	 * @param array<int, array<string, mixed>> $ids What the wiki says about a page, by its ID.
	 * @param array<int, array<string, mixed>> $histories The page with all of its edits, by the ID of the page.
	 * @param array<string, bool|string> $options
	 * @param ?callable(): bool $shouldStop
	 */
	private function import(
		array $pages,
		array $logs,
		array $infos,
		array $ids,
		array $histories,
		array $options,
		?callable $shouldStop
	): RemoteImportResult {
		$responses = [];
		foreach ( $infos as $title => $info ) {
			$query = http_build_query( [ 'titles' => $title, 'prop' => 'info', 'inprop' => 'protection' ] );
			$responses[self::QUERY . '&' . $query] = json_encode( $info );
		}

		foreach ( $ids as $id => $info ) {
			$query = http_build_query( [ 'pageids' => $id, 'prop' => 'info', 'inprop' => 'protection' ] );
			$responses[self::QUERY . '&' . $query] = json_encode( $info );
		}

		foreach ( $histories as $id => $page ) {
			$responses[self::QUERY . "&prop=revisions&pageids=$id&"] = json_encode( [
				'query' => [ 'pages' => [ $page ] ],
			] );
		}

		$fetcher = new FakeRemoteFetcher( $responses + [
			self::QUERY . '&generator=allpages' => json_encode( [ 'query' => [ 'pages' => [] ] ] ),
			self::QUERY . '&list=protectedtitles' => json_encode( [ 'query' => [ 'protectedtitles' => [] ] ] ),
			self::QUERY . '&list=logevents' => json_encode( [ 'query' => [ 'logevents' => $logs ] ] ),
			self::QUERY . '&list=allrevisions' => json_encode( [ 'query' => [ 'allrevisions' => $pages ] ] ),
			self::QUERY . '&meta=siteinfo' => json_encode( [ 'query' => [
				'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
				'namespaces' => [ '0' => [ 'name' => '', 'canonical' => '', 'content' => true ] ],
				'statistics' => [ 'pages' => 2, 'edits' => 3, 'images' => 0 ],
			] ] ),
		] );

		$this->setService( 'RequestImport.RemoteFetcher', $fetcher );
		$services = $this->getServiceContainer();
		$services->resetServiceForTesting( 'RequestImport.RemoteWikiClient' );
		$services->resetServiceForTesting( 'RequestImport.RemoteImporter' );

		$importer = $services->getService( 'RequestImport.RemoteImporter' );
		'@phan-var RemoteImporter $importer';

		$remote = new RemoteRequest(
			0,
			self::API,
			'Example',
			'',
			'',
			2,
			3,
			0,
			RemoteImportOptions::fromArray( $options ),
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
			$shouldStop,
			null,
			0,
			false
	,
			null
		);
	}

	private function getTitle( string $name ): Title {
		return Title::makeTitle( NS_MAIN, $name );
	}

	private function getText( Title $title ): string {
		$content = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title )->getContent();
		$this->assertInstanceOf( TextContent::class, $content );
		return $content->getText();
	}

	private function countRows( string $table, string $field, int $value ): int {
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( $table )
			->where( [ $field => $value ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	private function getPageId( string $name ): int {
		return $this->getTitle( $name )->getArticleID( IDBAccessObject::READ_LATEST );
	}

	public function testFirstImportReplaysNothing(): void {
		$logs = [ $this->newLog( 'delete', 'delete', self::SECOND, [] ) ];
		$result = $this->import( $this->newPages(), $logs, [], [], [], [], null );

		$this->assertNull( $result->resumedFrom );
		$this->assertSame( 0, $result->replay->archived );
		$this->assertGreaterThan( 0, $this->getPageId( self::SECOND ) );
	}

	public function testPageThatWasMovedIsMovedHere(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$before = $this->getPageId( self::FIRST );

		$moved = 'Remote moved page';
		$redirect = $this->newPage( 779, self::FIRST, [
			$this->newRevision( 903, '2020-02-01T00:00:00Z', "#REDIRECT [[$moved]]" ),
		] );
		$pages = $this->newPages();
		$pages[0]['title'] = $moved;
		$pages[] = $redirect;

		$result = $this->import(
			$pages,
			[ $this->newLog( 'move', 'move', self::FIRST, [ 'target_ns' => 0, 'target_title' => $moved ] ) ],
			[ $moved => $this->newInfo( $moved, 777, [] ), self::FIRST => $this->newInfo( self::FIRST, 779, [] ) ],
			[],
			[ 779 => $redirect ],
			[],
			null
		);

		$this->assertSame( 1, $result->replay->moved );
		$this->assertSame( $before, $this->getPageId( $moved ) );
		$this->assertSame( 'Second text', $this->getText( $this->getTitle( $moved ) ) );
		$this->assertSame( "#REDIRECT [[$moved]]", $this->getText( $this->getTitle( self::FIRST ) ) );
		$this->assertNotSame( $before, $this->getPageId( self::FIRST ) );
		$this->assertSame( 2, $this->countRows( 'revision', 'rev_page', $before ) );
	}

	public function testMoveOverAPageThatWasDeletedArchivesThatPage(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$other = $this->getPageId( self::SECOND );
		$this->assertGreaterThan( 0, $other );

		// The first page takes the title of the second, which was deleted for it.
		$pages = [ $this->newPages()[0] ];
		$pages[0]['title'] = self::SECOND;

		$result = $this->import(
			$pages,
			[ $this->newLog( 'move', 'move', self::FIRST, [ 'target_ns' => 0, 'target_title' => self::SECOND ] ) ],
			[
				self::SECOND => $this->newInfo( self::SECOND, 777, [] ),
				self::FIRST => $this->newInfo( self::FIRST, null, [] ),
			],
			[ 778 => $this->newInfo( self::SECOND, null, [] ) ],
			[],
			[],
			null
		);

		$this->assertSame( 1, $result->replay->moved );
		$this->assertSame( 1, $result->replay->archived );
		$this->assertSame( 'Second text', $this->getText( $this->getTitle( self::SECOND ) ) );
		$this->assertSame( 0, $this->getPageId( self::FIRST ) );
		$this->assertSame( 1, $this->countRows( 'archive', 'ar_page_id', $other ) );
	}

	public function testPageThatWasDeletedIsArchivedAndComesBackWhenRestored(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$pageId = $this->getPageId( self::SECOND );

		$result = $this->import(
			[ $this->newPages()[0] ],
			[ $this->newLog( 'delete', 'delete', self::SECOND, [] ) ],
			[ self::SECOND => $this->newInfo( self::SECOND, null, [] ) ],
			[],
			[],
			[],
			null
		);

		$this->assertSame( 1, $result->replay->archived );
		$this->assertSame( 0, $this->getPageId( self::SECOND ) );
		$this->assertSame( 1, $this->countRows( 'archive', 'ar_page_id', $pageId ) );

		$map = $this->getServiceContainer()->getService( 'RequestImport.RemoteIdMap' );
		'@phan-var RemoteIdMap $map';
		$this->assertSame( [], $map->getMany( self::API, WikiMap::getCurrentWikiId(), RemoteIdType::Page, [ 778 ] ) );
		$archived = $map->getMany( self::API, WikiMap::getCurrentWikiId(), RemoteIdType::Archive, [ 902 ] );
		$this->assertCount( 1, $archived );

		$restored = $this->import(
			$this->newPages(),
			[ $this->newLog( 'delete', 'restore', self::SECOND, [] ) ],
			[ self::SECOND => $this->newInfo( self::SECOND, 778, [] ) ],
			[],
			[ 778 => $this->newPages()[1] ],
			[],
			null
		);

		$this->assertSame( 1, $restored->replay->restored );
		$this->assertSame( 'Other text', $this->getText( $this->getTitle( self::SECOND ) ) );
		$this->assertSame( 0, $this->countRows( 'archive', 'ar_rev_id', $archived[902] ) );
		$this->assertSame( 1, $this->countRows( 'revision', 'rev_id', $this->getLatest( self::SECOND ) ) );
		$this->assertCount(
			1,
			$map->getMany( self::API, WikiMap::getCurrentWikiId(), RemoteIdType::Revision, [ 902 ] )
		);
	}

	private function getLatest( string $name ): int {
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'page_latest' )
			->from( 'page' )
			->where( [ 'page_id' => $this->getPageId( $name ) ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	public function testPageThatWasNeverImportedIsNotDeleted(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$this->editPage( 'Local only page', 'Written here' );

		$result = $this->import(
			$this->newPages(),
			[ $this->newLog( 'delete', 'delete', 'Local only page', [] ) ],
			[ 'Local only page' => $this->newInfo( 'Local only page', null, [] ) ],
			[],
			[],
			[],
			null
		);

		$this->assertSame( 0, $result->replay->archived );
		$this->assertGreaterThan( 0, $this->getPageId( 'Local only page' ) );
	}

	public function testProtectionIsPutOnAgainAndTakenOff(): void {
		$options = [ 'protections' => true ];
		$this->import( $this->newPages(), [], [], [], [], $options, null );
		$pageId = $this->getPageId( self::SECOND );
		$this->assertSame( 0, $this->countRows( 'page_restrictions', 'pr_page', $pageId ) );

		$result = $this->import(
			$this->newPages(),
			[ $this->newLog( 'protect', 'protect', self::SECOND, [] ) ],
			[ self::SECOND => $this->newInfo( self::SECOND, 778, [
				[ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity' ],
			] ) ],
			[],
			[],
			$options,
			null
		);

		$this->assertSame( 1, $result->replay->protections );
		$this->assertSame( 1, $this->countRows( 'page_restrictions', 'pr_page', $pageId ) );

		$this->import(
			$this->newPages(),
			[ $this->newLog( 'protect', 'unprotect', self::SECOND, [] ) ],
			[ self::SECOND => $this->newInfo( self::SECOND, 778, [] ) ],
			[],
			[],
			$options,
			null
		);

		$this->assertSame( 0, $this->countRows( 'page_restrictions', 'pr_page', $pageId ) );
	}

	public function testReplayThatRunsOutOfTimeCarriesOnFromWhereItStopped(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$pages = [ $this->newPages()[0] ];
		$logs = [ $this->newLog( 'delete', 'delete', self::SECOND, [] ) ];
		$infos = [ self::SECOND => $this->newInfo( self::SECOND, null, [] ) ];

		try {
			$this->import( $pages, $logs, $infos, [], [], [], static fn (): bool => true );
			$this->fail( 'The replay went on after its time was used' );
		} catch ( RemoteTimeLimitReached ) {
			$state = new RemoteSyncState( $this->getServiceContainer()->getConnectionProvider() );
			$this->assertSame(
				'20200201000000',
				$state->get( self::API, WikiMap::getCurrentWikiId(), RemoteSyncKind::Replay )
			);
			$this->assertGreaterThan( 0, $this->getPageId( self::SECOND ) );
		}

		$result = $this->import( $pages, $logs, $infos, [], [], [], null );

		$this->assertSame( 1, $result->replay->archived );
		$this->assertSame( 0, $this->getPageId( self::SECOND ) );
	}

	public function testReplayingTheSameChangesAgainChangesNothing(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$pages = [ $this->newPages()[0] ];
		$logs = [ $this->newLog( 'delete', 'delete', self::SECOND, [] ) ];
		$infos = [ self::SECOND => $this->newInfo( self::SECOND, null, [] ) ];

		$this->import( $pages, $logs, $infos, [], [], [], null );
		$again = $this->import( $pages, $logs, $infos, [], [], [], null );

		$this->assertSame( 0, $again->replay->archived );
		$this->assertSame( 0, $this->getPageId( self::SECOND ) );
	}

	public function testOnlyPagesInTheListAreBroughtUpToDate(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$other = $this->getPageId( self::SECOND );

		$result = $this->import(
			[ $this->newPages()[0] ],
			[ $this->newLog( 'delete', 'delete', self::SECOND, [] ) ],
			[ self::SECOND => $this->newInfo( self::SECOND, null, [] ) ],
			[],
			[],
			[ 'pageids' => '777' ],
			null
		);

		$this->assertSame( 0, $result->replay->archived );
		$this->assertSame( $other, $this->getPageId( self::SECOND ) );
	}

	public function testPageInTheListIsBroughtUpToDate(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );

		$result = $this->import(
			[ $this->newPages()[0] ],
			[ $this->newLog( 'delete', 'delete', self::SECOND, [] ) ],
			[ self::SECOND => $this->newInfo( self::SECOND, null, [] ) ],
			[],
			[],
			[ 'pageids' => '778' ],
			null
		);

		$this->assertSame( 1, $result->replay->archived );
		$this->assertSame( 0, $this->getPageId( self::SECOND ) );
	}

	public function testEditsThatWereImportedIntoAPageAreWritten(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$pageId = $this->getPageId( self::FIRST );

		$older = $this->newRevision( 899, '2019-12-31T00:00:00Z', 'Imported text' );
		$history = $this->newPage( 777, self::FIRST, [
			$older,
			$this->newRevision( 900, '2020-01-01T00:00:00Z', 'First text' ),
			$this->newRevision( 901, '2020-01-02T00:00:00Z', 'Second text' ),
		] );

		$this->import(
			[ $this->newPages()[0] ],
			[ $this->newLog( 'import', 'interwiki', self::FIRST, [] ) ],
			[ self::FIRST => $this->newInfo( self::FIRST, 777, [] ) ],
			[],
			[ 777 => $history ],
			[],
			null
		);

		$this->assertSame( 3, $this->countRows( 'revision', 'rev_page', $pageId ) );
		$this->assertSame( 'Second text', $this->getText( $this->getTitle( self::FIRST ) ) );
	}

	public function testHistoryThatWasMergedIsMovedToItsPage(): void {
		$this->import( $this->newPages(), [], [], [], [], [], null );
		$first = $this->getPageId( self::FIRST );
		$second = $this->getPageId( self::SECOND );

		$redirect = '#REDIRECT [[' . self::SECOND . ']]';
		$merged = $this->newPage( 778, self::SECOND, [
			$this->newRevision( 900, '2020-01-01T00:00:00Z', 'First text' ),
			$this->newRevision( 901, '2020-01-02T00:00:00Z', 'Second text' ),
			$this->newRevision( 902, '2020-01-03T00:00:00Z', 'Other text' ),
		] );
		$left = $this->newPage( 777, self::FIRST, [
			$this->newRevision( 903, '2020-02-01T00:00:00Z', $redirect ),
		] );

		$result = $this->import(
			[ $left ],
			[ $this->newLog( 'merge', 'merge', self::FIRST, [
				'dest_ns' => 0,
				'dest_title' => self::SECOND,
				'mergepoint' => '2020-01-02T00:00:00Z',
			] ) ],
			[
				self::SECOND => $this->newInfo( self::SECOND, 778, [] ),
				self::FIRST => $this->newInfo( self::FIRST, 777, [] ),
			],
			[],
			[ 778 => $merged, 777 => $left ],
			[],
			null
		);

		$this->assertSame( 2, $result->replay->merged );
		$this->assertSame( 3, $this->countRows( 'revision', 'rev_page', $second ) );
		$this->assertSame( 1, $this->countRows( 'revision', 'rev_page', $first ) );
		$this->assertSame( 'Other text', $this->getText( $this->getTitle( self::SECOND ) ) );
		$this->assertSame( $redirect, $this->getText( $this->getTitle( self::FIRST ) ) );
	}
}
