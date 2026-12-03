<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\Content\TextContent;
use MediaWiki\MainConfigNames;
use MediaWiki\Permissions\Authority;
use MediaWiki\Tests\Unit\Permissions\MockAuthorityTrait;
use MediaWiki\Tests\User\TempUser\TempUserTestTrait;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Remote\RemoteCheckResult;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteIdType;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteImportResult;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Remote\RemoteTimeLimitReached;
use Miraheze\RequestImport\Request\RequestStage;
use Miraheze\RequestImport\Tests\Unit\Remote\FakeRemoteFetcher;
use Wikimedia\Rdbms\IDBAccessObject;
use function array_map;
use function array_merge;
use function array_values;
use function base64_decode;
use function bin2hex;
use function http_build_query;
use function implode;
use function iterator_to_array;
use function json_encode;
use function ltrim;
use function random_bytes;
use function serialize;
use function sha1;
use function str_repeat;
use function str_replace;
use function strlen;
use function unserialize;
use function Wikimedia\base_convert;
use const NS_FILE;
use const NS_MAIN;
use const NS_MEDIAWIKI;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteLogWriter
 * @covers \Miraheze\RequestImport\Remote\RemoteRevisionWriter
 * @covers \Miraheze\RequestImport\Remote\RemoteDeletedFile
 * @covers \Miraheze\RequestImport\Remote\RemoteDeletedFileImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteDeletedFilesResult
 * @covers \Miraheze\RequestImport\Remote\RemoteExtrasImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteProtection
 * @covers \Miraheze\RequestImport\Remote\RemoteProtectionReader
 * @covers \Miraheze\RequestImport\Remote\RemoteProtectionWriter
 * @covers \Miraheze\RequestImport\Remote\RemoteImportOptions
 * @covers \Miraheze\RequestImport\Remote\RemoteExtrasChecker
 * @covers \Miraheze\RequestImport\Remote\RemoteFileChecker
 * @covers \Miraheze\RequestImport\Remote\RemoteFileReader
 * @covers \Miraheze\RequestImport\Remote\RemoteFileVerifier
 * @covers \Miraheze\RequestImport\Remote\RemoteInterwikiWriter
 * @covers \Miraheze\RequestImport\Remote\RemoteRevisionChecker
 * @covers \Miraheze\RequestImport\Remote\RemoteRevisionReader
 * @covers \Miraheze\RequestImport\Remote\RemoteSyncTime
 * @covers \Miraheze\RequestImport\Remote\RemoteVerifier
 * @covers \Miraheze\RequestImport\Remote\RemoteBlock
 * @covers \Miraheze\RequestImport\Remote\RemoteGroupGranter
 * @covers \Miraheze\RequestImport\Remote\RemoteImportLogger
 * @covers \Miraheze\RequestImport\Remote\RemoteStubUserNames
 * @covers \Miraheze\RequestImport\Remote\RemoteUser
 * @covers \Miraheze\RequestImport\Remote\RemoteUserChecker
 * @covers \Miraheze\RequestImport\Remote\RemoteUserImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteUserReader
 * @covers \Miraheze\RequestImport\Remote\RemoteUserResolver
 * @covers \Miraheze\RequestImport\Claim\StubAccounts
 */
class RemoteImporterTest extends MediaWikiIntegrationTestCase {

	use MockAuthorityTrait;
	use TempUserTestTrait;

	private const string API = 'https://example.org/w/api.php';
	private const string QUERY = self::API . '?action=query&format=json&formatversion=2';

	private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGA'
		. 'hKmMIQAAAABJRU5ErkJggg==';

	/** @var list<array<string, mixed>> What the wiki answers for its deleted pages. */
	private array $deleted = [];

	/** @var list<array<string, mixed>> What the wiki answers for its deleted files. */
	private array $deletedFiles = [];

	/** @var array<string, string> What addresses answer with in place of what they do, by what they start with. */
	private array $overrides = [];

	/** @var ?Authority Who the import is for, or null if no page is left out for the rights that they lack. */
	private ?Authority $requester = null;

	protected function setUp(): void {
		parent::setUp();

		$this->disableAutoCreateTempUser();

		$this->overrideConfigValue( MainConfigNames::VirtualDomainsMapping, [
			'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
		] );
	}

	/**
	 * @param list<array<string, mixed>> $pages
	 * @param int $revisions
	 * @param array<string, list<array<string, mixed>>> $logs The lines of the logs, by type.
	 * @return array<string, string>
	 */
	private function newResponses( array $pages, int $revisions, array $logs ): array {
		$responses = [];
		$query = http_build_query( [
			'list' => 'logevents',
			'ledir' => 'newer',
			'lelimit' => 500,
			'leprop' => 'ids|title|type|user|timestamp|comment|details|tags',
		] );

		$responses[self::QUERY . '&' . $query] = json_encode( [
			'query' => [ 'logevents' => array_merge( ...array_values( $logs ) ) ],
		] );

		// A rerun looks at the pages that the logs are about, to see what became of them.
		$known = [ 'Remote moved page' => null, 'Remote import page' => 777, 'Remote other page' => 778 ];
		foreach ( $known as $title => $id ) {
			$query = http_build_query( [ 'titles' => $title, 'prop' => 'info', 'inprop' => 'protection' ] );
			$responses[self::QUERY . '&' . $query] = json_encode( [ 'query' => [ 'pages' => [ $id === null ?
				[ 'ns' => 0, 'title' => $title, 'missing' => true ] :
				[ 'pageid' => $id, 'ns' => 0, 'title' => $title ]
			] ] ] );
		}

		foreach ( $pages as $page ) {
			$responses[self::QUERY . "&prop=revisions&pageids={$page['pageid']}&"] = json_encode( [
				'query' => [ 'pages' => [ $page ] ],
			] );
		}

		return $this->overrides + $responses + [
			self::QUERY . '&list=filearchive' => json_encode( [
				'query' => [ 'filearchive' => $this->deletedFiles ],
			] ),
			self::QUERY . '&generator=allimages' => json_encode( [ 'query' => [ 'pages' => [] ] ] ),
			self::QUERY . '&list=alldeletedrevisions' => json_encode( [
				'query' => [ 'alldeletedrevisions' => $this->deleted ],
			] ),
			self::QUERY . '&list=allrevisions' => json_encode( [ 'query' => [ 'allrevisions' => $pages ] ] ),
			self::QUERY . '&meta=siteinfo' => json_encode( [
				'query' => [
					'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
					'namespaces' => [ '0' => [ 'name' => '', 'canonical' => '', 'content' => true ] ],
					'statistics' => [ 'pages' => 2, 'edits' => $revisions, 'images' => 0 ],
				],
			] ),
		];
	}

	/** @return array<string, mixed> */
	private function newRevision(
		int $id,
		string $timestamp,
		string $user,
		string $text,
		string $model
	): array {
		return [
			'revid' => $id,
			'timestamp' => $timestamp,
			'user' => $user,
			'comment' => "Edit $id",
			'sha1' => '',
			'slots' => [ 'main' => [ 'contentmodel' => $model, 'contentformat' => 'text/x-wiki', 'content' => $text ] ],
		];
	}

	/** @return list<array<string, mixed>> */
	private function newPages(): array {
		return [
			[
				'pageid' => 777,
				'ns' => 0,
				'title' => 'Remote import page',
				'revisions' => [
					$this->newRevision( 900, '2020-01-01T00:00:00Z', '192.0.2.1', 'First text', 'wikitext' ),
					$this->newRevision( 901, '2020-01-02T00:00:00Z', 'RemoteWriter', 'Second text', 'wikitext' ),
				],
			],
			[
				'pageid' => 778,
				'ns' => 0,
				'title' => 'Remote other page',
				'revisions' => [
					$this->newRevision( 902, '2020-01-03T00:00:00Z', 'RemoteWriter', 'Other text', 'wikitext' ),
				],
			],
		];
	}

	/**
	 * @param list<array<string, mixed>> $pages
	 * @param array<string, mixed> $options
	 * @param int $revisions
	 * @param array<string, list<array<string, mixed>>> $logs
	 * @return array{0: RemoteImportResult, 1: list<array{int, int}>} What was done, and how far each batch got.
	 */
	private function import( array $pages, array $options, int $revisions, array $logs ): array {
		return $this->importWith( $pages, $options, $revisions, $logs, null, null, false );
	}

	/**
	 * @param list<array<string, mixed>> $pages
	 * @param array<string, mixed> $options
	 * @param int $revisions
	 * @param array<string, list<array<string, mixed>>> $logs
	 * @param ?callable(): bool $shouldStop
	 * @param ?callable(RequestStage): void $onStage
	 * @param bool $pagesDone
	 * @return array{0: RemoteImportResult, 1: list<array{int, int}>} What was done, and how far each batch got.
	 */
	private function importWith(
		array $pages,
		array $options,
		int $revisions,
		array $logs,
		?callable $shouldStop,
		?callable $onStage,
		bool $pagesDone
	): array {
		$this->setService(
			'RequestImport.RemoteFetcher',
			new FakeRemoteFetcher( $this->newResponses( $pages, $revisions, $logs ) )
		);

		$importer = $this->getServiceContainer()->getService( 'RequestImport.RemoteImporter' );
		'@phan-var RemoteImporter $importer';

		$remote = new RemoteRequest(
			0,
			self::API,
			'Example',
			'',
			'',
			2,
			$revisions,
			0,
			RemoteImportOptions::fromArray( $options ),
			[]
		);

		$calls = [];
		$result = $importer->import(
			0,
			$remote,
			WikiMap::getCurrentWikiId(),
			'remote',
			static function ( int $done, int $total ) use ( &$calls ): void {
				$calls[] = [ $done, $total ];
			},
			true,
			$shouldStop,
			$onStage,
			0,
			$pagesDone,
			$this->requester
		);

		$this->assertInstanceOf( RemoteImportResult::class, $result );
		return [ $result, $calls ];
	}

	private function getText( Title $title ): string {
		$content = $this->getServiceContainer()->getWikiPageFactory()->newFromTitle( $title )->getContent();
		$this->assertInstanceOf( TextContent::class, $content );
		return $content->getText();
	}

	/** @return list<string> */
	private function getRevisionUsers( Title $title ): array {
		$users = [];
		$store = $this->getServiceContainer()->getRevisionStore();
		$result = $this->getDb()->newSelectQueryBuilder()
			->select( 'rev_id' )
			->from( 'revision' )
			->where( [ 'rev_page' => $title->getArticleID( IDBAccessObject::READ_LATEST ) ] )
			->orderBy( 'rev_timestamp' )
			->caller( __METHOD__ )
			->fetchFieldValues();

		foreach ( $result as $id ) {
			$users[] = $store->getRevisionById( (int)$id )->getUser()->getName();
		}

		return $users;
	}

	public function testPagesAndTheirHistoryAreImported(): void {
		[ $result, $calls ] = $this->import( $this->newPages(), [], 3, [] );

		$this->assertSame( 3, $result->added );
		$this->assertSame( 0, $result->skipped );
		$this->assertSame( [ [ 3, 3 ] ], $calls );

		$title = Title::makeTitle( NS_MAIN, 'Remote import page' );
		$this->assertTrue( $title->exists() );
		$this->assertSame( 'Second text', $this->getText( $title ) );
		$this->assertSame( [ '192.0.2.1', 'remote>RemoteWriter' ], $this->getRevisionUsers( $title ) );
		$this->assertSame( 'Other text', $this->getText( Title::makeTitle( NS_MAIN, 'Remote other page' ) ) );
	}

	/** @return list<array<string, mixed>> */
	private function newPagesWithAScript(): array {
		$this->overrides[self::QUERY . '&meta=siteinfo'] = json_encode( [
			'query' => [
				'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
				'namespaces' => [
					'0' => [ 'name' => '', 'canonical' => '', 'content' => true ],
					'8' => [ 'name' => 'MediaWiki', 'canonical' => 'MediaWiki', 'content' => false ],
				],
				'statistics' => [ 'pages' => 3, 'edits' => 4, 'images' => 0 ],
			],
		] );

		return [
			...$this->newPages(),
			[
				'pageid' => 779,
				'ns' => 8,
				'title' => 'MediaWiki:Common.js',
				'revisions' => [
					$this->newRevision( 903, '2020-01-04T00:00:00Z', 'RemoteWriter', 'alert( 1 );', 'javascript' ),
				],
			],
		];
	}

	public function testPagesThatNeedRightsTheRequesterLacksAreLeftOutAndSaid(): void {
		$this->requester = $this->mockAnonNullAuthority();
		[ $result ] = $this->import( $this->newPagesWithAScript(), [], 4, [] );

		$this->assertSame( 3, $result->added );
		$this->assertFalse( Title::makeTitle( NS_MEDIAWIKI, 'Common.js' )->exists() );
		$this->assertTrue( Title::makeTitle( NS_MAIN, 'Remote import page' )->exists() );

		$notices = implode( "\n", $result->notices );
		$this->assertStringContainsString( 'the rights editinterface, editsitejs here', $notices );
		$this->assertStringContainsString( 'MediaWiki:Common.js', $notices );
	}

	public function testPagesThatNeedRightsAreImportedForARequesterWithThem(): void {
		$this->requester = $this->mockAnonAuthorityWithPermissions( [ 'editinterface', 'editsitejs' ] );
		[ $result ] = $this->import( $this->newPagesWithAScript(), [], 4, [] );

		$this->assertSame( 4, $result->added );
		$this->assertTrue( Title::makeTitle( NS_MEDIAWIKI, 'Common.js' )->exists() );
		$this->assertStringNotContainsString( 'were left out, as the requester', implode( "\n", $result->notices ) );
	}

	public function testImportStopsWhenTheTimeIsUsedAndCarriesOnLater(): void {
		try {
			$this->importWith( $this->newPages(), [], 3, [], static fn (): bool => true, null, false );
			$this->fail( 'The import went on after its time was used' );
		} catch ( RemoteTimeLimitReached ) {
			// What was read before it stopped is kept.
			$this->assertTrue( Title::makeTitle( NS_MAIN, 'Remote import page' )->exists() );
		}

		[ $result ] = $this->import( $this->newPages(), [], 3, [] );

		$this->assertSame( 0, $result->added );
		$this->assertSame( 'Second text', $this->getText( Title::makeTitle( NS_MAIN, 'Remote import page' ) ) );
	}

	public function testFilesAreDoneInTheirOwnStage(): void {
		$stages = [];
		$onStage = static function ( RequestStage $stage ) use ( &$stages ): void {
			$stages[] = $stage;
		};

		$this->importWith( $this->newPages(), [], 3, [], null, $onStage, false );

		$this->assertSame( [ RequestStage::Files ], $stages );
	}

	public function testEachPartThatWasAskedForHasItsOwnStage(): void {
		$stages = [];
		$onStage = static function ( RequestStage $stage ) use ( &$stages ): void {
			$stages[] = $stage;
		};

		$this->useProtectedPage( 'sysop' );
		$options = [ 'deleted' => true, 'logs' => true, 'protections' => true ];
		$this->importWith( $this->newPages(), $options, 3, [], null, $onStage, false );

		$this->assertSame(
			[
				RequestStage::DeletedPages,
				RequestStage::Logs,
				RequestStage::Extras,
				RequestStage::Files,
				RequestStage::DeletedFiles,
			],
			$stages
		);
	}

	public function testPagesAreLeftAloneWhenTheyWereDoneBefore(): void {
		[ $result ] = $this->importWith( $this->newPages(), [], 3, [], null, null, true );

		$this->assertSame( 0, $result->added );
		$this->assertFalse( Title::makeTitle( NS_MAIN, 'Remote import page' )->exists() );
	}

	public function testEditsOfAPageAreChainedAndThePageIsPointedAtTheNewest(): void {
		$this->import( $this->newPages(), [], 3, [] );

		$title = Title::makeTitle( NS_MAIN, 'Remote import page' );
		$rows = $this->getDb()->newSelectQueryBuilder()
			->select( [ 'rev_id', 'rev_parent_id' ] )
			->from( 'revision' )
			->where( [ 'rev_page' => $title->getArticleID( IDBAccessObject::READ_LATEST ) ] )
			->orderBy( 'rev_timestamp' )
			->caller( __METHOD__ )
			->fetchResultSet();

		$rows = iterator_to_array( $rows, false );
		$this->assertCount( 2, $rows );
		$this->assertSame( 0, (int)$rows[0]->rev_parent_id );
		$this->assertSame( (int)$rows[0]->rev_id, (int)$rows[1]->rev_parent_id );

		$this->assertSame(
			(int)$rows[1]->rev_id,
			(int)$this->getDb()->newSelectQueryBuilder()
				->select( 'page_latest' )
				->from( 'page' )
				->where( [ 'page_id' => $title->getArticleID( IDBAccessObject::READ_LATEST ) ] )
				->caller( __METHOD__ )
				->fetchField()
		);
	}

	/** @return list<array<string, mixed>> */
	private function newDeletedPages(): array {
		return [ [
			'pageid' => 555,
			'ns' => 0,
			'title' => 'Remote deleted page',
			'revisions' => [
				$this->newRevision( 800, '2019-01-01T00:00:00Z', 'RemoteWriter', 'Old text', 'wikitext' ),
				$this->newRevision( 801, '2019-01-02T00:00:00Z', 'RemoteWriter', 'Newer old text', 'wikitext' ),
			],
		] ];
	}

	/** @return list<object> */
	private function getArchiveRows(): array {
		return iterator_to_array( $this->getDb()->newSelectQueryBuilder()
			->select( [ 'ar_page_id', 'ar_parent_id', 'ar_rev_id', 'ar_title' ] )
			->from( 'archive' )
			->where( [ 'ar_title' => 'Remote_deleted_page' ] )
			->orderBy( 'ar_timestamp' )
			->caller( __METHOD__ )
			->fetchResultSet(), false );
	}

	public function testDeletedPagesAreNotImportedUnlessAskedFor(): void {
		$this->deleted = $this->newDeletedPages();
		[ $result ] = $this->import( $this->newPages(), [], 3, [] );

		$this->assertSame( 0, $result->deletedAdded );
		$this->assertSame( [], $this->getArchiveRows() );
	}

	public function testDeletedPagesAreArchivedAndStayDeleted(): void {
		$this->deleted = $this->newDeletedPages();
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 2, $result->deletedAdded );
		$this->assertSame( 0, $result->deletedSkipped );
		$this->assertFalse( Title::makeTitle( NS_MAIN, 'Remote deleted page' )->exists() );

		$rows = $this->getArchiveRows();
		$this->assertCount( 2, $rows );
		$this->assertSame( (int)$rows[0]->ar_rev_id, (int)$rows[1]->ar_parent_id );
		$this->assertNull( $rows[0]->ar_page_id );
		$this->assertSame(
			[],
			$this->getDb()->newSelectQueryBuilder()
				->select( 'rev_id' )
				->from( 'revision' )
				->where( [ 'rev_id' => array_map( static fn ( object $row ): int => (int)$row->ar_rev_id, $rows ) ] )
				->caller( __METHOD__ )
				->fetchFieldValues()
		);
	}

	public function testDeletedPagesKeepTheirIdsWhenAskedFor(): void {
		$this->deleted = $this->newDeletedPages();
		$this->import( $this->newPages(), [ 'deleted' => true, 'preserveids' => true ], 3, [] );

		$rows = $this->getArchiveRows();
		$this->assertSame( [ 800, 801 ], array_map( static fn ( object $row ): int => (int)$row->ar_rev_id, $rows ) );
		$this->assertSame( 555, (int)$rows[0]->ar_page_id );
	}

	public function testDeletedPagesAreNotArchivedTwice(): void {
		$this->deleted = $this->newDeletedPages();
		$this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 0, $result->deletedAdded );
		$this->assertCount( 2, $this->getArchiveRows() );
	}

	/** @return array{0: string, 1: string, 2: string} The content of a deleted file, its name, and its storage key. */
	private function newDeletedFile( string $content ): array {
		return $this->newDeletedFileAs( $content, 'png', 'png' );
	}

	/**
	 * @param string $content
	 * @param string $extension The extension of the name of the file, or empty for a name with none.
	 * @param string $stored The extension that the wiki keeps the file under.
	 * @return array{0: string, 1: string, 2: string} The content of a deleted file, its name, and its storage key.
	 */
	private function newDeletedFileAs( string $content, string $extension, string $stored ): array {
		// The files that are kept stay between tests, so each one is of its own and is not here already.
		$name = 'Remote_deleted_' . bin2hex( random_bytes( 6 ) ) . ( $extension === '' ? '' : ".$extension" );
		// A file that is kept must pass what an upload does, so those that are pictures are one.
		$content = ( $stored === 'png' ? base64_decode( self::PNG ) . ' ' : '' ) .
			$content . ' ' . bin2hex( random_bytes( 6 ) );
		$sha1 = sha1( $content );
		$key = ltrim( base_convert( $sha1, 16, 36, 40 ), '0' ) . ".$stored";

		$this->deletedFiles = [ [
			'name' => $name,
			'timestamp' => '2019-05-06T07:08:09Z',
			'user' => 'RemoteWriter',
			'description' => 'Why it was uploaded',
			'size' => strlen( $content ),
			'width' => 10,
			'height' => 20,
			'bitdepth' => 8,
			'mime' => 'image/png',
			'mediatype' => 'BITMAP',
			'metadata' => [ [ 'name' => 'frames', 'value' => 1 ] ],
			'sha1' => $sha1,
		] ];

		return [ $content, $name, $key ];
	}

	/** Makes the page for restoring the file give an address that the file can be saved from. */
	private function offerDeletedFile( string $content, string $name, string $key ): void {
		$this->offerDeletedFileAt( $content, $name, $key, '' );
	}

	/**
	 * @param string $content
	 * @param string $name
	 * @param string $key
	 * @param string $start What comes before the path in the address that the page gives, if it gives it in full.
	 */
	private function offerDeletedFileAt( string $content, string $name, string $key, string $start ): void {
		$base = 'https://example.org/w/index.php?title=Special';
		$link = "$start/w/index.php?title=Special:Undelete&amp;target=File%3A$name&amp;file=$key&amp;token=abc%2B%5C";

		$this->overrides = [
			"$base:Undelete&target=File%3A$name&file=" => $content,
			"$base%3AUndelete&target=File%3A$name" => "<html><body><a href=\"$link\">Restore</a></body></html>",
		];
	}

	/** @return list<object> */
	private function getDeletedFileRows( string $name ): array {
		return iterator_to_array( $this->getDb()->newSelectQueryBuilder()
			->select( '*' )
			->from( 'filearchive' )
			->where( [ 'fa_name' => $name ] )
			->caller( __METHOD__ )
			->fetchResultSet(), false );
	}

	private function hasDeletedFile( string $key ): bool {
		$repo = $this->getServiceContainer()->getRepoGroup()->getLocalRepo();
		return $repo->fileExists( $repo->getZonePath( 'deleted' ) . '/' . $repo->getDeletedHashPath( $key ) . $key );
	}

	public function testDeletedFilesAreNotImportedUnlessAskedFor(): void {
		[ $content, $name, $key ] = $this->newDeletedFile( 'Content of a deleted file' );
		$this->offerDeletedFile( $content, $name, $key );

		[ $result ] = $this->import( $this->newPages(), [], 3, [] );

		$this->assertSame( 0, $result->deletedFiles->added );
		$this->assertSame( [], $this->getDeletedFileRows( $name ) );
	}

	public function testDeletedFilesAreKeptWithTheirFile(): void {
		[ $content, $name, $key ] = $this->newDeletedFile( 'Content of a deleted file' );
		$this->offerDeletedFile( $content, $name, $key );

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 1, $result->deletedFiles->added );
		$this->assertSame( 0, $result->deletedFiles->skipped );
		$this->assertSame( 0, $result->deletedFiles->missing );

		$rows = $this->getDeletedFileRows( $name );
		$this->assertCount( 1, $rows );
		$this->assertSame( $key, $rows[0]->fa_storage_key );
		$this->assertSame( 'deleted', $rows[0]->fa_storage_group );
		$this->assertSame( strlen( $content ), (int)$rows[0]->fa_size );
		$this->assertSame( 10, (int)$rows[0]->fa_width );
		$this->assertSame( 20, (int)$rows[0]->fa_height );
		$this->assertSame( 'image', $rows[0]->fa_major_mime );
		$this->assertSame( 'png', $rows[0]->fa_minor_mime );
		$this->assertSame( 'BITMAP', $rows[0]->fa_media_type );
		$this->assertSame( serialize( [ [ 'name' => 'frames', 'value' => 1 ] ] ), $rows[0]->fa_metadata );
		$this->assertTrue( $this->hasDeletedFile( $key ) );
		$this->assertFalse( Title::makeTitle( NS_FILE, $name )->exists() );
	}

	public function testDeletedFilesAreNotKeptTwice(): void {
		[ $content, $name, $key ] = $this->newDeletedFile( 'Content of a deleted file' );
		$this->offerDeletedFile( $content, $name, $key );

		$this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 0, $result->deletedFiles->added );
		$this->assertSame( 0, $result->deletedFiles->missing );
		$this->assertCount( 1, $this->getDeletedFileRows( $name ) );
	}

	public function testDeletedFileThatTheWikiDoesNotGiveIsToldOf(): void {
		[ , $name, $key ] = $this->newDeletedFile( 'Content of a deleted file' );

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 1, $result->deletedFiles->added );
		$this->assertSame( 1, $result->deletedFiles->missing );
		$this->assertCount( 1, $this->getDeletedFileRows( $name ) );
		$this->assertFalse( $this->hasDeletedFile( $key ) );
	}

	public function testDeletedFileWithAnotherFileThanItsHashIsNotSaved(): void {
		[ , $name, $key ] = $this->newDeletedFile( 'Content of a deleted file' );
		$this->offerDeletedFile( 'A page that says the file is not there', $name, $key );

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 1, $result->deletedFiles->missing );
		$this->assertFalse( $this->hasDeletedFile( $key ) );
	}

	/** @return array<string, array{string}> */
	public static function provideDeletedFileAddresses(): array {
		return [
			'from the root of the wiki' => [ '' ],
			'without a scheme' => [ '//example.org' ],
			'in full' => [ 'https://example.org' ],
		];
	}

	/** @dataProvider provideDeletedFileAddresses */
	public function testDeletedFileIsSavedFromAddressesOfAnyKind( string $start ): void {
		[ $content, $name, $key ] = $this->newDeletedFile( 'Content of a deleted file' );
		$this->offerDeletedFileAt( $content, $name, $key, $start );

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 1, $result->deletedFiles->added );
		$this->assertSame( 0, $result->deletedFiles->missing );
		$this->assertTrue( $this->hasDeletedFile( $key ) );
	}

	/** @return array<string, array{string, string}> */
	public static function provideExtensionsThatAreKeptUnderAnother(): array {
		return [
			'jpeg' => [ 'jpeg', 'jpg' ],
			'jpeg in capitals' => [ 'JPEG', 'jpg' ],
			'ogv' => [ 'ogv', 'ogg' ],
			'an extension that is kept' => [ 'gif', 'gif' ],
		];
	}

	/** @dataProvider provideExtensionsThatAreKeptUnderAnother */
	public function testDeletedFileIsKeptUnderTheExtensionThatTheWikiKeepsItUnder(
		string $extension,
		string $stored
	): void {
		[ $content, $name, $key ] = $this->newDeletedFileAs( 'Content of a deleted file', $extension, $stored );
		$this->offerDeletedFile( $content, $name, $key );

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$rows = $this->getDeletedFileRows( $name );
		$this->assertSame( 1, $result->deletedFiles->added );
		$this->assertCount( 1, $rows );
		$this->assertStringEndsWith( ".$stored", $rows[0]->fa_storage_key );
		$this->assertSame( $key, $rows[0]->fa_storage_key );
	}

	public function testDeletedFileThatIsAScriptIsNotSaved(): void {
		$this->overrideConfigValue( MainConfigNames::FileExtensions, [ 'png', 'svg' ] );
		[ $content, $name, $key ] = $this->newDeletedFileAs(
			'<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
			'svg',
			'svg'
		);
		$this->offerDeletedFile( $content, $name, $key );

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 1, $result->deletedFiles->added );
		$this->assertSame( 1, $result->deletedFiles->missing );
		$this->assertFalse( $this->hasDeletedFile( $key ) );
	}

	public function testDeletedFileWithAnExtensionThatIsNotAllowedIsNotSaved(): void {
		[ $content, $name, $key ] = $this->newDeletedFileAs( 'Content of a deleted file', 'exe', 'exe' );
		$this->offerDeletedFile( $content, $name, $key );

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 1, $result->deletedFiles->missing );
		$this->assertFalse( $this->hasDeletedFile( $key ) );
	}

	public function testEditThatIsBiggerThanAPageCanBeIsLeftOut(): void {
		$this->overrideConfigValue( MainConfigNames::MaxArticleSize, 1 );
		$pages = $this->newPages();
		$pages[0]['revisions'] = [
			$this->newRevision( 900, '2020-01-01T00:00:00Z', '192.0.2.1', str_repeat( 'a', 2048 ), 'wikitext' ),
			$this->newRevision( 901, '2020-01-02T00:00:00Z', 'RemoteWriter', 'Second text', 'wikitext' ),
		];

		[ $result ] = $this->import( $pages, [], 3, [] );

		$this->assertGreaterThan( 0, $result->skipped );
		$this->assertCount( 1, $result->notices );
		$this->assertStringContainsString( 'were left out (1)', $result->notices[0] );
		$this->assertStringContainsString( 'Remote import page (edit 900)', $result->notices[0] );
		$this->assertSame( 'Second text', $this->getText( Title::makeTitle( NS_MAIN, 'Remote import page' ) ) );
	}

	public function testDeletedFileWithoutAnExtensionIsLeftOut(): void {
		[ , $name ] = $this->newDeletedFileAs( 'Content of a deleted file', '', 'png' );

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 0, $result->deletedFiles->added );
		$this->assertSame( 1, $result->deletedFiles->skipped );
		$this->assertSame( [], $this->getDeletedFileRows( $name ) );
	}

	public function testEveryVersionOfADeletedFileIsKept(): void {
		[ $first, $name, $firstKey ] = $this->newDeletedFile( 'First version' );
		$firstVersion = $this->deletedFiles[0];
		[ $second, , $secondKey ] = $this->newDeletedFile( 'Second version' );
		$secondVersion = [ 'name' => $name, 'timestamp' => '2019-06-07T07:08:09Z' ] + $this->deletedFiles[0];
		$this->deletedFiles = [ $firstVersion, $secondVersion ];

		$base = 'https://example.org/w/index.php?title=Special';
		$links = '';
		foreach ( [ $firstKey, $secondKey ] as $key ) {
			$links .= '<a href="/w/index.php?title=Special:Undelete&amp;target=File%3A' . $name .
				"&amp;file=$key&amp;token=abc\">Restore</a>";
		}

		$this->overrides = [
			"$base:Undelete&target=File%3A$name&file=$firstKey" => $first,
			"$base:Undelete&target=File%3A$name&file=$secondKey" => $second,
			"$base%3AUndelete&target=File%3A$name" => "<html><body>$links</body></html>",
		];

		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 2, $result->deletedFiles->added );
		$this->assertSame( 0, $result->deletedFiles->missing );
		$this->assertCount( 2, $this->getDeletedFileRows( $name ) );
		$this->assertTrue( $this->hasDeletedFile( $firstKey ) );
		$this->assertTrue( $this->hasDeletedFile( $secondKey ) );
	}

	public function testOnlyThePagesInTheListAreImported(): void {
		[ $result ] = $this->import( $this->newPages(), [ 'pageids' => '778' ], 3, [] );

		$this->assertSame( 1, $result->added );
		$this->assertSame( 0, $result->skipped );
		$this->assertTrue( Title::makeTitle( NS_MAIN, 'Remote other page' )->exists() );
		$this->assertFalse( Title::makeTitle( NS_MAIN, 'Remote import page' )->exists() );
	}

	public function testEveryPageIsImportedWithoutAList(): void {
		[ $result ] = $this->import( $this->newPages(), [ 'pageids' => '' ], 3, [] );

		$this->assertSame( 3, $result->added );
	}

	public function testDeletedFileIsSavedFromTheFolderOfImagesWhenItIsGiven(): void {
		[ $content, $name, $key ] = $this->newDeletedFile( 'Content of a deleted file' );
		$this->overrides = [
			"https://images.example.org/w/images/deleted/$key[0]/$key[1]/$key[2]/$key" => $content,
		];

		[ $result ] = $this->import(
			$this->newPages(),
			[ 'deleted' => true, 'imagesurl' => 'https://images.example.org/w/images/' ],
			3,
			[]
		);

		$this->assertSame( 1, $result->deletedFiles->added );
		$this->assertSame( 0, $result->deletedFiles->missing );
		$this->assertCount( 1, $this->getDeletedFileRows( $name ) );
		$this->assertTrue( $this->hasDeletedFile( $key ) );
	}

	public function testDeletedFileThatIsNotInTheFolderOfImagesIsToldOf(): void {
		[ , $name, $key ] = $this->newDeletedFile( 'Content of a deleted file' );

		[ $result ] = $this->import(
			$this->newPages(),
			[ 'deleted' => true, 'imagesurl' => 'https://images.example.org/w/images' ],
			3,
			[]
		);

		$this->assertSame( 1, $result->deletedFiles->added );
		$this->assertSame( 1, $result->deletedFiles->missing );
		$this->assertCount( 1, $this->getDeletedFileRows( $name ) );
		$this->assertFalse( $this->hasDeletedFile( $key ) );
	}

	public function testOnlyDeletedEditsOfThePagesInTheListAreKept(): void {
		$this->deleted = $this->newDeletedPages();
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true, 'pageids' => '778' ], 3, [] );

		$this->assertSame( 0, $result->deletedAdded );
		$this->assertSame( [], $this->getArchiveRows() );
		$this->assertSame( 0, $this->getCheck( $result, 'Deleted edits' )->checked );
	}

	public function testDeletedEditsOfAPageInTheListAreKept(): void {
		$this->deleted = $this->newDeletedPages();
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true, 'pageids' => '555|778' ], 3, [] );

		$this->assertSame( 2, $result->deletedAdded );
		$this->assertCount( 2, $this->getArchiveRows() );
		$this->assertSame( 2, $this->getCheck( $result, 'Deleted edits' )->checked );
	}

	public function testOnlyProtectionsOfThePagesInTheListAreImported(): void {
		$this->overrides = [
			self::QUERY . '&prop=info&inprop=protection&pageids=778' => json_encode( [ 'query' => [ 'pages' => [ [
				'pageid' => 778,
				'ns' => 0,
				'title' => 'Remote other page',
				'protection' => [ [ 'type' => 'edit', 'level' => 'sysop', 'expiry' => 'infinity' ] ],
			] ] ] ] ),
		];

		[ $result ] = $this->import( $this->newPages(), [ 'protections' => true, 'pageids' => '778' ], 3, [] );

		$this->assertSame( 1, $result->extras->protectionsAdded );
		$check = $this->getCheck( $result, 'Protections' );
		$this->assertSame( 1, $check->checked );
		$this->assertSame( 0, $check->problems );
		$this->assertSame( [ 'sysop' ], $this->getEditProtection( 'Remote other page' ) );
		$this->assertSame( [], $this->getEditProtection( 'Remote import page' ) );
	}

	/** @return list<string> */
	private function getEditProtection( string $name ): array {
		return $this->getDb()->newSelectQueryBuilder()
			->select( 'pr_level' )
			->from( 'page_restrictions' )
			->join( 'page', null, 'pr_page = page_id' )
			->where( [
				'page_namespace' => NS_MAIN,
				'page_title' => str_replace( ' ', '_', $name ),
				'pr_type' => 'edit',
			] )
			->caller( __METHOD__ )
			->fetchFieldValues();
	}

	public function testEditThatWasLeftEmptyIsGivenTheTextOfTheWiki(): void {
		$pages = $this->newPages();
		$pages[0]['revisions'][0]['slots']['main']['content'] = '';
		$pages[0]['revisions'][0]['sha1'] = sha1( 'First text' );
		$real = $this->newPages()[0];
		$real['revisions'][0]['sha1'] = sha1( 'First text' );
		$this->overrides = [
			self::QUERY . '&prop=revisions&revids=900&' => json_encode( [ 'query' => [ 'pages' => [ $real ] ] ] ),
		];

		[ $result ] = $this->import( $pages, [], 3, [] );

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertSame( 1, $check->repaired );
		$this->assertSame( 0, $check->problems );

		$map = $this->getServiceContainer()->getService( 'RequestImport.RemoteIdMap' );
		'@phan-var RemoteIdMap $map';
		$localId = $map->get( self::API, WikiMap::getCurrentWikiId(), RemoteIdType::Revision, 900 );
		$this->assertNotNull( $localId );

		$revision = $this->getServiceContainer()->getRevisionLookup()->getRevisionById( $localId );
		$this->assertNotNull( $revision );
		$content = $revision->getContent( 'main' );
		$this->assertInstanceOf( TextContent::class, $content );
		$this->assertSame( 'First text', $content->getText() );
	}

	public function testEditThatDiffersButIsNotEmptyIsOnlyToldOf(): void {
		$pages = $this->newPages();
		$pages[0]['revisions'][0]['sha1'] = sha1( 'Not the text that is here' );

		[ $result ] = $this->import( $pages, [], 3, [] );

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertSame( 0, $check->repaired );
		$this->assertSame( 1, $check->problems );
		$this->assertSame( [ 'Edit 900 has different text' ], $check->examples );
	}

	private function getCheck( RemoteImportResult $result, string $name ): RemoteCheckResult {
		foreach ( $result->verification->checks as $check ) {
			if ( $check->name === $name ) {
				return $check;
			}
		}

		$this->fail( "The import did not compare $name" );
	}

	public function testEditsAreAllComparedAfterTheImport(): void {
		[ $result ] = $this->import( $this->newPages(), [], 3, [] );

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertSame( 3, $check->checked );
		$this->assertSame( 0, $check->problems );
		$this->assertSame( 0, $check->repaired );
		$this->assertSame( '', $check->error );
	}

	public function testOnlyEditsOfThePagesInTheListAreCompared(): void {
		[ $result ] = $this->import( $this->newPages(), [ 'pageids' => '778' ], 3, [] );

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertSame( 1, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	public function testWhatIsKeptNextToEditsIsOnlyComparedWhenItWasImported(): void {
		[ $result ] = $this->import( $this->newPages(), [], 3, [] );

		$names = array_map(
			static fn ( RemoteCheckResult $check ): string => $check->name,
			$result->verification->checks
		);

		$this->assertSame( [ 'Edits', 'File versions' ], $names );
	}

	public function testLogLinesAreComparedAfterTheImport(): void {
		[ $result ] = $this->import( $this->newPages(), [ 'logs' => true ], 3, $this->newLogs() );

		$check = $this->getCheck( $result, 'Log lines' );
		$this->assertGreaterThan( 0, $check->checked );
		$this->assertSame( 0, $check->problems );
		$this->assertSame( '', $check->error );
	}

	public function testDeletedEditsAreComparedAfterTheImport(): void {
		$this->deleted = $this->newDeletedPages();
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$check = $this->getCheck( $result, 'Deleted edits' );
		$this->assertSame( 2, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	public function testInterwikiIsComparedAfterTheImport(): void {
		$this->overrides = [
			self::QUERY . '&meta=siteinfo&siprop=interwikimap' => json_encode( [ 'query' => [ 'interwikimap' => [
				[ 'prefix' => 'remoteother', 'url' => 'https://other.example.org/wiki/$1' ],
			] ] ] ),
		];

		[ $result ] = $this->import( $this->newPages(), [ 'interwiki' => true ], 3, [] );

		$check = $this->getCheck( $result, 'Interwiki' );
		$this->assertSame( 1, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	private function useProtectedPage( string $level ): void {
		$this->overrides = [
			self::QUERY . '&generator=allpages&gapnamespace=0' => json_encode( [ 'query' => [ 'pages' => [ [
				'pageid' => 777,
				'ns' => 0,
				'title' => 'Remote import page',
				'protection' => [ [ 'type' => 'edit', 'level' => $level, 'expiry' => 'infinity' ] ],
			] ] ] ] ),
			self::QUERY . '&list=protectedtitles' => json_encode( [ 'query' => [ 'protectedtitles' => [] ] ] ),
		];
	}

	public function testProtectionsAreComparedAfterTheImport(): void {
		$this->useProtectedPage( 'sysop' );
		[ $result ] = $this->import( $this->newPages(), [ 'protections' => true ], 3, [] );

		$check = $this->getCheck( $result, 'Protections' );
		$this->assertSame( 1, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	public function testProtectionThatCouldNotBeKeptIsToldOf(): void {
		$this->useProtectedPage( 'a-level-that-is-not-here' );
		[ $result ] = $this->import( $this->newPages(), [ 'protections' => true ], 3, [] );

		$check = $this->getCheck( $result, 'Protections' );
		$this->assertSame( 1, $check->checked );
		$this->assertSame( 1, $check->problems );
		$this->assertSame(
			[ 'Remote import page is not protected from edit at the level a-level-that-is-not-here on this wiki' ],
			$check->examples
		);
	}

	public function testIdsAreKeptWhenAskedFor(): void {
		$this->import( $this->newPages(), [ 'preserveids' => true ], 3, [] );

		$title = Title::makeTitle( NS_MAIN, 'Remote import page' );
		$this->assertSame( 777, $title->getArticleID( IDBAccessObject::READ_LATEST ) );
		$this->assertSame( 901, $title->getLatestRevID( IDBAccessObject::READ_LATEST ) );
		$other = Title::makeTitle( NS_MAIN, 'Remote other page' );
		$this->assertSame( 778, $other->getArticleID( IDBAccessObject::READ_LATEST ) );
	}

	public function testIdsAreNotKeptOnAWikiWithContentUnlessItIsEmptiedFirst(): void {
		$this->editPage( 'Existing page', 'Text' );

		$this->import( $this->newPages(), [ 'preserveids' => true ], 3, [] );
		$title = Title::makeTitle( NS_MAIN, 'Remote import page' );
		$this->assertNotSame( 777, $title->getArticleID( IDBAccessObject::READ_LATEST ) );
	}

	public function testWikiIsEmptiedFirstWhenAskedFor(): void {
		$this->editPage( 'Existing page', 'Text' );

		$this->import( $this->newPages(), [ 'clearwiki' => true, 'preserveids' => true ], 3, [] );

		$existing = Title::makeTitle( NS_MAIN, 'Existing page' );
		$this->assertSame( 0, $existing->getArticleID( IDBAccessObject::READ_LATEST ) );
		$title = Title::makeTitle( NS_MAIN, 'Remote import page' );
		$this->assertSame( 777, $title->getArticleID( IDBAccessObject::READ_LATEST ) );
	}

	public function testWikiIsEmptiedOnlyOnceForARequest(): void {
		$this->import( $this->newPages(), [ 'clearwiki' => true ], 3, [] );
		$this->editPage( 'Later page', 'Text' );

		$this->import( $this->newPages(), [ 'clearwiki' => true ], 3, [] );

		$later = Title::makeTitle( NS_MAIN, 'Later page' );
		$this->assertGreaterThan( 0, $later->getArticleID( IDBAccessObject::READ_LATEST ) );
	}

	public function testIdsAreNotKeptUnlessAskedFor(): void {
		$this->import( $this->newPages(), [], 3, [] );

		$title = Title::makeTitle( NS_MAIN, 'Remote import page' );
		$this->assertNotSame( 777, $title->getArticleID( IDBAccessObject::READ_LATEST ) );
	}

	public function testIdsOfTheImportedWikiAreRemembered(): void {
		$this->import( $this->newPages(), [], 3, [] );

		$map = $this->getServiceContainer()->getService( 'RequestImport.RemoteIdMap' );
		'@phan-var RemoteIdMap $map';

		$pageId = $map->get( self::API, WikiMap::getCurrentWikiId(), RemoteIdType::Page, 777 );
		$this->assertSame(
			Title::makeTitle( NS_MAIN, 'Remote import page' )->getArticleID( IDBAccessObject::READ_LATEST ),
			$pageId
		);
		$this->assertCount(
			3,
			$map->getMany( self::API, WikiMap::getCurrentWikiId(), RemoteIdType::Revision, [ 900, 901, 902 ] )
		);
	}

	public function testImportingAgainAddsNothing(): void {
		$this->import( $this->newPages(), [], 3, [] );
		[ $result ] = $this->import( $this->newPages(), [], 3, [] );

		$this->assertSame( 0, $result->added );
		$pageId = Title::makeTitle( NS_MAIN, 'Remote import page' )->getArticleID( IDBAccessObject::READ_LATEST );
		$this->assertSame( 2, (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'COUNT(*)' )
			->from( 'revision' )
			->where( [ 'rev_page' => $pageId ] )
			->caller( __METHOD__ )
			->fetchField() );
	}

	public function testEditsWithAContentModelThatIsNotHereAreSkipped(): void {
		$pages = [ [
			'pageid' => 9,
			'ns' => 0,
			'title' => 'Remote odd page',
			'revisions' => [ $this->newRevision( 50, '2020-01-01T00:00:00Z', 'RemoteWriter', 'x', 'no-such-model' ) ],
		] ];

		[ $result ] = $this->import( $pages, [], 1, [] );

		$this->assertSame( 0, $result->added );
		$this->assertSame( 1, $result->skipped );
		$this->assertFalse( Title::makeTitle( NS_MAIN, 'Remote odd page' )->exists( IDBAccessObject::READ_LATEST ) );
	}

	/** @return array<string, list<array<string, mixed>>> */
	private function newLogs(): array {
		return [
			'move' => [ [
				'logid' => 40,
				'ns' => 0,
				'title' => 'Remote import page',
				'type' => 'move',
				'action' => 'move',
				'user' => 'RemoteWriter',
				'timestamp' => '2020-02-01T00:00:00Z',
				'comment' => 'Moved it',
				'params' => [ 'target_ns' => 0, 'target_title' => 'Remote moved page', 'suppressredirect' => true ],
			] ],
			'delete' => [ [
				'logid' => 41,
				'ns' => 0,
				'title' => 'Remote other page',
				'type' => 'delete',
				'action' => 'delete',
				'user' => '192.0.2.1',
				'timestamp' => '2020-02-02T00:00:00Z',
				'comment' => 'Deleted it',
				'params' => [],
			], [
				// A wiki leaves out the page when it hides what was done.
				'logid' => 42,
				'type' => 'delete',
				'action' => 'delete',
				'actionhidden' => true,
				'timestamp' => '2020-02-03T00:00:00Z',
			] ],
		];
	}

	/** @return list<object> */
	private function getLogRows(): array {
		return iterator_to_array( $this->getDb()->newSelectQueryBuilder()
			->select( [ 'log_id', 'log_type', 'log_action', 'log_title', 'log_params', 'log_deleted' ] )
			->from( 'logging' )
			->where( [
				'log_type' => [ 'move', 'delete' ],
				'log_title' => [ 'Remote_import_page', 'Remote_other_page', '' ],
			] )
			->orderBy( 'log_timestamp' )
			->caller( __METHOD__ )
			->fetchResultSet(), false );
	}

	public function testLogsAreNotImportedUnlessAskedFor(): void {
		[ $result ] = $this->import( $this->newPages(), [], 3, $this->newLogs() );

		$this->assertSame( 0, $result->logsAdded );
		$this->assertSame( [], $this->getLogRows() );
	}

	public function testLogsAreImportedWhenAskedFor(): void {
		[ $result ] = $this->import( $this->newPages(), [ 'logs' => true ], 3, $this->newLogs() );

		$this->assertSame( 3, $result->logsAdded );
		$this->assertSame( 0, $result->logsSkipped );

		$rows = $this->getLogRows();
		$this->assertCount( 3, $rows );
		$this->assertSame( 'move', $rows[0]->log_type );
		$this->assertSame(
			[ '4::target' => 'Remote moved page', '5::noredir' => 1 ],
			unserialize( $rows[0]->log_params )
		);
		$this->assertSame( 'delete', $rows[1]->log_type );
		$this->assertSame( '', $rows[2]->log_title );
		$this->assertSame( 1, (int)$rows[2]->log_deleted );
	}

	public function testLogsKeepTheirIdsWhenAskedFor(): void {
		$this->import( $this->newPages(), [ 'logs' => true, 'preserveids' => true ], 3, $this->newLogs() );

		$this->assertSame(
			[ '40', '41', '42' ],
			array_map( static fn ( object $row ): string|int => $row->log_id, $this->getLogRows() )
		);
	}

	public function testLogsAreNotAddedTwice(): void {
		$this->import( $this->newPages(), [ 'logs' => true ], 3, $this->newLogs() );
		[ $result ] = $this->import( $this->newPages(), [ 'logs' => true ], 3, $this->newLogs() );

		$this->assertSame( 0, $result->logsAdded );
		$this->assertCount( 3, $this->getLogRows() );
	}

	private function refuse( string $list ): void {
		$this->overrides = [
			self::QUERY . "&list=$list" => json_encode( [
				'error' => [ 'code' => 'permissiondenied', 'info' => 'You need a right.' ],
			] ),
		];
	}

	public function testDeletedEditsThatTheWikiDoesNotAllowAreLeftOutAndSaid(): void {
		$this->refuse( 'alldeletedrevisions' );
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 3, $result->added );
		$this->assertSame( 0, $result->deletedAdded );
		$this->assertCount( 1, $result->notices );
		$this->assertStringContainsString( 'deleted edits were left out', $result->notices[0] );
		$this->assertStringContainsString( 'permissiondenied for alldeletedrevisions', $result->notices[0] );
	}

	public function testDeletedFilesThatTheWikiDoesNotAllowAreLeftOutAndSaid(): void {
		$this->refuse( 'filearchive' );
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( 3, $result->added );
		$this->assertSame( 0, $result->deletedFiles->added );
		$this->assertCount( 1, $result->notices );
		$this->assertStringContainsString( 'deleted files were left out', $result->notices[0] );
		$this->assertStringContainsString( 'permissiondenied for filearchive', $result->notices[0] );
	}

	public function testNothingIsSaidToBeLeftOutWhenNothingWasRefused(): void {
		[ $result ] = $this->import( $this->newPages(), [ 'deleted' => true ], 3, [] );

		$this->assertSame( [], $result->notices );
	}

	/**
	 * @param list<array<string, mixed>> $users
	 * @return array<string, string> What the address of the users answers with, which is also what is asked for by
	 *  their IDs and for the members of a group.
	 */
	private function newUserResponses( array $users ): array {
		return [ self::QUERY . '&list=users' => json_encode( [ 'query' => [ 'users' => $users ] ] ) ];
	}

	/** @return array<string, mixed> */
	private function newRemoteWriter( string $name, array $groups ): array {
		return [
			'userid' => 5,
			'name' => $name,
			'registration' => '2019-05-06T07:08:09Z',
			'editcount' => 42,
			'groupmemberships' => array_map(
				static fn ( string $group ): array => [ 'group' => $group, 'expiry' => 'infinity' ],
				$groups
			),
		];
	}

	private function getActorUser( string $name ): int {
		return (int)$this->getDb()->newSelectQueryBuilder()
			->select( 'actor_user' )
			->from( 'actor' )
			->where( [ 'actor_name' => $name ] )
			->caller( __METHOD__ )
			->fetchField();
	}

	public function testAccountsAreNotMadeUnlessAskedFor(): void {
		$this->overrides = $this->newUserResponses( [ $this->newRemoteWriter( 'RemoteWriter', [] ) ] );
		[ $result ] = $this->import( $this->newPages(), [], 3, [] );

		$user = $this->getServiceContainer()->getUserFactory()->newFromName( 'RemoteWriter' );
		$this->assertFalse( $user->isRegistered() );
		$this->assertSame( [], $result->notices );
	}

	public function testAccountsAreMadeForTheUsersThatDidSomething(): void {
		$this->overrides = $this->newUserResponses( [ $this->newRemoteWriter( 'RemoteWriter', [] ) ] );
		[ $result ] = $this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$user = $this->getServiceContainer()->getUserFactory()->newFromName( 'RemoteWriter' );
		$this->assertNotNull( $user );
		$this->assertTrue( $user->isRegistered() );
		$this->assertSame( 42, $user->getEditCount() );
		$this->assertSame(
			'20190506070809',
			$this->getServiceContainer()->getUserRegistrationLookup()->getRegistration( $user )
		);

		// What the user did is theirs, and a user that is not one stays as it was.
		$this->assertSame( $user->getId(), $this->getActorUser( 'RemoteWriter' ) );
		$this->assertSame( 0, $this->getActorUser( '192.0.2.1' ) );
		$this->assertSame( 0, $this->getActorUser( 'remote>RemoteWriter' ) );

		$map = $this->getServiceContainer()->getService( 'RequestImport.RemoteIdMap' );
		'@phan-var RemoteIdMap $map';
		$this->assertSame( $user->getId(), $map->get( self::API, WikiMap::getCurrentWikiId(), RemoteIdType::User, 5 ) );

		$this->assertContains(
			'1 accounts were made for the users, and what 1 names did was credited to them.',
			$result->notices
		);

		$check = $this->getCheck( $result, 'Account names' );
		$this->assertSame( 1, $check->checked );
		$this->assertSame( 0, $check->problems );
	}

	public function testNameThatAUserHasHereGetsTheSuffix(): void {
		$factory = $this->getServiceContainer()->getUserFactory();
		$factory->newFromName( 'RemoteWriter' )?->addToDatabase();

		$this->overrides = $this->newUserResponses( [ $this->newRemoteWriter( 'RemoteWriter', [] ) ] );
		[ $result ] = $this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$local = $factory->newFromName( 'RemoteWriter' );
		$this->assertNotNull( $local );
		$this->assertTrue( $local->isRegistered() );
		$this->assertSame( $local->getId(), $this->getActorUser( 'RemoteWriter' ) );

		$stub = $factory->newFromName( 'RemoteWriter@conflict', 'none' );
		$this->assertTrue( $stub?->isRegistered() );
		$this->assertSame( $stub->getId(), $this->getActorUser( 'RemoteWriter@conflict' ) );
		$this->assertContains(
			'1 names are used by a user here, so their accounts have @conflict after the name.',
			$result->notices
		);

		// An account that waits for the name is not a problem.
		$this->assertSame( 0, $this->getCheck( $result, 'Account names' )->problems );
	}

	public function testNameOfAUserThatIsGoneKeepsThePrefix(): void {
		$this->overrides = $this->newUserResponses( [ [ 'name' => 'RemoteWriter', 'missing' => true ] ] );
		[ $result ] = $this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$user = $this->getServiceContainer()->getUserFactory()->newFromName( 'RemoteWriter' );
		$this->assertFalse( $user->isRegistered() );
		$this->assertSame( 0, $this->getActorUser( 'remote>RemoteWriter' ) );
		$this->assertContains(
			'1 names are not of a user of the imported wiki any more, or are hidden, so what they did keeps ' .
				'the prefix.',
			$result->notices
		);
		$this->assertSame( 0, $this->getCheck( $result, 'Account names' )->checked );
	}

	public function testAccountThatNobodyTookOverGetsTheNameThatTheUserHasNow(): void {
		$this->overrides = $this->newUserResponses( [ $this->newRemoteWriter( 'RemoteWriter', [] ) ] );
		$this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$this->overrides = $this->newUserResponses( [ $this->newRemoteWriter( 'RemoteRenamed', [] ) ] );
		[ $result ] = $this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$factory = $this->getServiceContainer()->getUserFactory();
		$this->assertTrue( $factory->newFromName( 'RemoteRenamed' )->isRegistered() );
		$this->assertFalse( $factory->newFromName( 'RemoteWriter' )->isRegistered() );
		$this->assertSame( 1, $this->getCheck( $result, 'Account names' )->repaired );
	}

	public function testAccountThatWasTakenOverKeepsItsName(): void {
		$this->overrides = $this->newUserResponses( [ $this->newRemoteWriter( 'RemoteWriter', [] ) ] );
		$this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$user = $this->getServiceContainer()->getUserFactory()->newFromName( 'RemoteWriter' );
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_password' => ':pbkdf2:sha512:1:1:a:b' ] )
			->where( [ 'user_id' => $user->getId() ] )
			->caller( __METHOD__ )
			->execute();

		$this->overrides = $this->newUserResponses( [ $this->newRemoteWriter( 'RemoteRenamed', [] ) ] );
		[ $result ] = $this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$this->assertTrue(
			$this->getServiceContainer()->getUserFactory()->newFromName( 'RemoteWriter' )->isRegistered()
		);
		$check = $this->getCheck( $result, 'Account names' );
		$this->assertSame( 0, $check->repaired );
		$this->assertSame( 0, $check->problems );
	}

	public function testGroupsAreGivenToTheAccountsWhenAsked(): void {
		$this->overrideConfigValues( [
			ConfigNames::GroupsMode => 'import',
			ConfigNames::Groups => [ 'bot' ],
		] );

		$this->overrides = $this->newUserResponses( [
			$this->newRemoteWriter( 'RemoteWriter', [ 'bot' ] ),
			[
				'userid' => 9,
				'name' => 'RemoteBot',
				'registration' => '2020-01-01T00:00:00Z',
				'editcount' => 0,
				'groupmemberships' => [ [ 'group' => 'bot', 'expiry' => 'infinity' ] ],
			],
		] ) + [
			self::QUERY . '&meta=siteinfo&siprop=usergroups' => json_encode( [
				'query' => [ 'usergroups' => [ [ 'name' => 'bot' ], [ 'name' => 'sysop' ] ] ],
			] ),
			self::QUERY . '&list=allusers&augroup=bot' => json_encode( [
				'query' => [ 'allusers' => [ [ 'userid' => 9, 'name' => 'RemoteBot' ] ] ],
			] ),
		];

		[ $result ] = $this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$factory = $this->getServiceContainer()->getUserFactory();
		$manager = $this->getServiceContainer()->getUserGroupManager();

		// One edited, and one did nothing but still had the group.
		$writer = $factory->newFromName( 'RemoteWriter' );
		$bot = $factory->newFromName( 'RemoteBot' );
		$this->assertNotNull( $writer );
		$this->assertNotNull( $bot );
		$this->assertContains( 'bot', $manager->getUserGroups( $writer ) );
		$this->assertContains( 'bot', $manager->getUserGroups( $bot ) );
		$this->assertContains(
			'2 accounts were made for the users, and what 1 names did was credited to them.',
			$result->notices
		);
		$this->assertContains( '2 groups were given to the accounts that were made.', $result->notices );

		$count = $this->getDb()->newSelectQueryBuilder()
			->select( '1' )
			->from( 'logging' )
			->where( [ 'log_type' => 'rights' ] )
			->caller( __METHOD__ )
			->fetchRowCount();
		$this->assertSame( 2, $count );
	}

	public function testNoGroupsAreGivenWithoutAMode(): void {
		$this->overrides = $this->newUserResponses( [ $this->newRemoteWriter( 'RemoteWriter', [ 'bot' ] ) ] );
		[ $result ] = $this->import( $this->newPages(), [ 'stubusers' => true ], 3, [] );

		$user = $this->getServiceContainer()->getUserFactory()->newFromName( 'RemoteWriter' );
		$this->assertNotNull( $user );
		$this->assertNotContains( 'bot', $this->getServiceContainer()->getUserGroupManager()->getUserGroups( $user ) );
		$this->assertContains(
			'1 accounts were made for the users, and what 1 names did was credited to them.',
			$result->notices
		);
	}

	/** @return array<string, string> */
	private function newBlockResponses( bool $hiddenToo ): array {
		$base = [ 'by' => 'RemoteAdmin', 'expiry' => 'infinity' ];

		$blocks = [
			$base + [
				'user' => 'RemoteWriter',
				'userid' => 5,
				'timestamp' => '2024-01-01T00:00:00Z',
				'reason' => 'Spam',
				'nocreate' => true,
				'autoblock' => true,
			],
			$base + [
				'user' => 'BlockedOnly',
				'userid' => 11,
				'timestamp' => '2024-01-02T00:00:00Z',
				'reason' => 'No edits',
			],
			$base + [
				'user' => '198.51.100.7',
				'timestamp' => '2024-01-03T00:00:00Z',
				'reason' => 'Address',
				'anononly' => true,
			],
			$base + [ 'user' => '203.0.113.0/24', 'timestamp' => '2024-01-04T00:00:00Z', 'reason' => 'Range' ],
			$base + [
				'user' => 'PartialUser',
				'userid' => 12,
				'timestamp' => '2024-01-05T00:00:00Z',
				'reason' => 'Part',
				'partial' => true,
				'restrictions' => [ 'namespaces' => [ 0 ], 'actions' => [ 'upload', 'unknown' ] ],
			],
			$base + [
				'user' => 'HiddenUser',
				'userid' => 13,
				'timestamp' => '2024-01-06T00:00:00Z',
				'reason' => 'Hidden',
				'hidden' => true,
			],
			[
				'user' => 'ExpiredUser',
				'userid' => 14,
				'by' => 'RemoteAdmin',
				'timestamp' => '2000-01-01T00:00:00Z',
				'expiry' => '2001-01-01T00:00:00Z',
			],
			[ 'user' => '#12345', 'automatic' => true, 'timestamp' => '2024-01-07T00:00:00Z', 'expiry' => 'infinity' ],
		];

		$users = [
			$this->newRemoteWriter( 'RemoteWriter', [] ),
			[ 'userid' => 11, 'name' => 'BlockedOnly', 'registration' => '2021-01-01T00:00:00Z', 'editcount' => 0 ],
			[ 'userid' => 12, 'name' => 'PartialUser', 'registration' => '2021-01-01T00:00:00Z', 'editcount' => 0 ],
		];

		if ( $hiddenToo ) {
			$users[] = [
				'userid' => 13,
				'name' => 'HiddenUser',
				'registration' => '2021-01-01T00:00:00Z',
				'editcount' => 0,
			];
		}

		return $this->newUserResponses( $users ) + [
			self::QUERY . '&list=blocks' => json_encode( [ 'query' => [ 'blocks' => $blocks ] ] ),
		];
	}

	public function testBlocksAreCopiedToUsersAddressesAndRanges(): void {
		$this->overrides = $this->newBlockResponses( false );
		[ $result ] = $this->import( $this->newPages(), [ 'stubusers' => true, 'blocks' => true ], 3, [] );

		$factory = $this->getServiceContainer()->getUserFactory();
		$store = $this->getServiceContainer()->getDatabaseBlockStore();

		$block = $store->newFromTarget( $factory->newFromName( 'RemoteWriter' ) );
		$this->assertNotNull( $block );
		$this->assertTrue( $block->isCreateAccountBlocked() );
		$this->assertTrue( $block->isAutoblocking() );
		$this->assertTrue( $block->isSitewide() );
		$this->assertSame( 'Spam', $block->getReasonComment()->text );
		$this->assertSame( 'infinity', $block->getExpiry() );
		$this->assertSame( '20240101000000', $block->getTimestamp() );

		$address = $store->newFromTarget( '198.51.100.7' );
		$this->assertNotNull( $address );
		$this->assertFalse( $address->isHardblock() );
		$this->assertNotNull( $store->newFromTarget( '203.0.113.0/24' ) );

		// A user that did nothing else but was blocked has an account for the block.
		$this->assertTrue( $factory->newFromName( 'BlockedOnly' )->isRegistered() );
		$this->assertNotNull( $store->newFromTarget( $factory->newFromName( 'BlockedOnly' ) ) );

		$partial = $store->newFromTarget( $factory->newFromName( 'PartialUser' ) );
		$this->assertNotNull( $partial );
		$this->assertFalse( $partial->isSitewide() );
		$this->assertCount( 2, $partial->getRestrictions() );

		// What hides the name needs the deleted things, and what is over or automatic cannot be copied.
		$this->assertFalse( $factory->newFromName( 'HiddenUser' )->isRegistered() );
		$this->assertFalse( $factory->newFromName( 'ExpiredUser' )->isRegistered() );

		$this->assertContains(
			'5 blocks were copied and 3 were left out, as they were over, hid the name of a user without the ' .
				'deleted things being imported, or were of a user that cannot have an account.',
			$result->notices
		);
		$this->assertStringContainsString(
			'accounts were made for users that were blocked',
			implode( "\n", $result->notices )
		);
	}

	public function testBlocksAreOnlyCopiedOnceAndBlocksThatHideTheNameWithTheDeletedThings(): void {
		$this->overrides = $this->newBlockResponses( true );
		$this->import( $this->newPages(), [ 'stubusers' => true, 'blocks' => true, 'deleted' => true ], 3, [] );
		[ $result ] = $this->import(
			$this->newPages(),
			[ 'stubusers' => true, 'blocks' => true, 'deleted' => true ],
			3,
			[]
		);

		$factory = $this->getServiceContainer()->getUserFactory();
		$hidden = $this->getServiceContainer()->getDatabaseBlockStore()
			->newFromTarget( $factory->newFromName( 'HiddenUser' ) );

		$this->assertNotNull( $hidden );
		$this->assertTrue( $hidden->getHideName() );

		// The second time has nothing to add, and nothing is added twice.
		$this->assertContains(
			'0 blocks were copied and 2 were left out, as they were over, hid the name of a user without the ' .
				'deleted things being imported, or were of a user that cannot have an account.',
			$result->notices
		);
	}

	public function testBlocksOfUsersWithoutAccountsAreLeftOutWhenNoAccountsAreMade(): void {
		$this->overrides = $this->newBlockResponses( false );
		[ $result ] = $this->import( $this->newPages(), [ 'blocks' => true ], 3, [] );

		$factory = $this->getServiceContainer()->getUserFactory();
		$store = $this->getServiceContainer()->getDatabaseBlockStore();

		$this->assertNull( $store->newFromTarget( $factory->newFromName( 'RemoteWriter' ) ) );
		$this->assertNotNull( $store->newFromTarget( '198.51.100.7' ) );
		$this->assertNotNull( $store->newFromTarget( '203.0.113.0/24' ) );
		$this->assertFalse( $factory->newFromName( 'BlockedOnly' )->isRegistered() );
		$this->assertContains(
			'2 blocks were copied and 6 were left out, as they were over, hid the name of a user without the ' .
				'deleted things being imported, or were of a user that cannot have an account.',
			$result->notices
		);
	}
}
