<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\MainConfigNames;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\RemoteCheckResult;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteIdType;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteImportResult;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Remote\RemoteSyncKind;
use Miraheze\RequestImport\Remote\RemoteSyncState;
use Miraheze\RequestImport\Tests\Unit\Remote\FakeRemoteFetcher;
use function array_filter;
use function array_values;
use function count;
use function json_encode;
use function sha1;
use function str_contains;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteSyncState
 * @covers \Miraheze\RequestImport\Remote\RemoteVerifier
 * @covers \Miraheze\RequestImport\Remote\RemoteIdMap
 * @covers \Miraheze\RequestImport\Remote\RemoteRevisionChecker
 * @covers \Miraheze\RequestImport\Remote\RemoteRevisionReader
 * @covers \Miraheze\RequestImport\Remote\RemoteSyncTime
 */
class RemoteSyncTest extends MediaWikiIntegrationTestCase {

	private const string API = 'https://example.org/w/api.php';
	private const string QUERY = self::API . '?action=query&format=json&formatversion=2';

	private FakeRemoteFetcher $fetcher;

	/** @var list<array{int, int}> How far the import said it was after each batch. */
	private array $progress = [];

	protected function setUp(): void {
		parent::setUp();

		$this->overrideConfigValue( MainConfigNames::VirtualDomainsMapping, [
			'virtual-requestimport' => [ 'db' => WikiMap::getCurrentWikiId() ],
		] );
	}

	/**
	 * @param array<int, string> $revisions The time of each edit, by its ID.
	 * @param string $sha1
	 * @param array<string, string> $overrides What addresses answer with in place of what they do, which is checked
	 *  before the rest, by what the address starts with.
	 */
	private function import( array $revisions, string $sha1, array $overrides ): RemoteImportResult {
		$edits = [];
		foreach ( $revisions as $id => $timestamp ) {
			$edits[] = [
				'revid' => $id,
				'timestamp' => $timestamp,
				'user' => 'RemoteWriter',
				'comment' => "Edit $id",
				'sha1' => $sha1,
				'slots' => [ 'main' => [ 'contentmodel' => 'wikitext', 'content' => 'Text' ] ],
			];
		}

		$sites = [
			'general' => [ 'sitename' => 'Example', 'generator' => 'MediaWiki 1.43.0', 'lang' => 'en' ],
			'namespaces' => [ '0' => [ 'name' => '', 'canonical' => '', 'content' => true ] ],
			'statistics' => [ 'pages' => 1, 'edits' => count( $revisions ), 'images' => 0 ],
		];

		$this->fetcher = new FakeRemoteFetcher( $overrides + [
			self::QUERY . '&list=allimages' => json_encode( [ 'query' => [ 'allimages' => [] ] ] ),
			self::QUERY . '&generator=allimages' => json_encode( [ 'query' => [ 'pages' => [] ] ] ),
			self::QUERY . '&list=logevents' => json_encode( [ 'query' => [ 'logevents' => [] ] ] ),
			self::QUERY . '&list=allrevisions' => json_encode( [ 'query' => [ 'allrevisions' => [ [
				'pageid' => 600,
				'ns' => 0,
				'title' => 'Sync page',
				'revisions' => $edits,
			] ] ] ] ),
			self::QUERY . '&meta=siteinfo' => json_encode( [ 'query' => $sites ] ),
		] );

		$this->useFetcher( $this->fetcher );

		$importer = $this->getServiceContainer()->getService( 'RequestImport.RemoteImporter' );
		'@phan-var RemoteImporter $importer';

		$count = count( $revisions );
		$remote = new RemoteRequest( 0, self::API, 'Example', '', '', 1, $count, 0, RemoteImportOptions::none(), [] );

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

	/** What reads the wiki is kept by the services that were made before, which have to be made again. */
	private function useFetcher( FakeRemoteFetcher $fetcher ): void {
		$this->setService( 'RequestImport.RemoteFetcher', $fetcher );
		$services = $this->getServiceContainer();
		$services->resetServiceForTesting( 'RequestImport.RemoteWikiClient' );
		$services->resetServiceForTesting( 'RequestImport.RemoteImporter' );
	}

	/** @return list<string> */
	private function getRevisionRequests(): array {
		return array_values( array_filter(
			$this->fetcher->requested,
			// The edits that are read to be imported, and not those that are read to be compared.
			static fn ( string $url ): bool => str_contains( $url, 'list=allrevisions' ) &&
				str_contains( $url, 'flags' )
		) );
	}

	private function getState(): RemoteSyncState {
		return new RemoteSyncState( $this->getServiceContainer()->getConnectionProvider() );
	}

	public function testFirstImportReadsEverythingAndRemembersHowFarItGot(): void {
		$result = $this->import( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '', [] );

		$this->assertNull( $result->resumedFrom );
		$this->assertSame( 2, $result->added );

		foreach ( $this->getRevisionRequests() as $url ) {
			$this->assertStringNotContainsString( 'arvstart', $url );
		}

		$this->assertSame(
			'20200102000000',
			$this->getState()->get( self::API, WikiMap::getCurrentWikiId(), RemoteSyncKind::Revisions )
		);
	}

	public function testSecondImportOnlyAsksForWhatIsNewAndAddsIt(): void {
		$this->import( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '', [] );
		$result = $this->import(
			[ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z', 12 => '2020-01-05T00:00:00Z' ],
			'',
			[]
		);

		$this->assertSame( '20200102000000', $result->resumedFrom );
		$this->assertSame( 1, $result->added );

		$requests = $this->getRevisionRequests();
		$this->assertCount( 1, $requests );
		$this->assertStringContainsString( 'arvstart=2020-01-01T00%3A00%3A00Z', $requests[0] );

		$this->assertSame(
			'20200105000000',
			$this->getState()->get( self::API, WikiMap::getCurrentWikiId(), RemoteSyncKind::Revisions )
		);
	}

	public function testEditsThatAreHereAlreadyAreNotAddedAgain(): void {
		$this->import( [ 10 => '2020-01-01T00:00:00Z' ], '', [] );
		$result = $this->import( [ 10 => '2020-01-01T00:00:00Z' ], '', [] );

		$this->assertSame( 0, $result->added );
		$this->assertSame( 0, $result->skipped );
	}

	public function testStateCanBeForgotten(): void {
		$state = $this->getState();
		$state->set( self::API, 'testwiki', RemoteSyncKind::Logs, '20210101000000' );

		$this->assertSame( '20210101000000', $state->get( self::API, 'testwiki', RemoteSyncKind::Logs ) );
		$this->assertNull( $state->get( self::API, 'otherwiki', RemoteSyncKind::Logs ) );

		$state->clear( self::API, 'testwiki' );
		$this->assertNull( $state->get( self::API, 'testwiki', RemoteSyncKind::Logs ) );
	}

	/**
	 * @param array<int, string> $times The time of each edit, by its ID.
	 * @param string $sha1 The hash that the wiki gives each edit.
	 * @return array<string, string> The answer for the edits that are read to compare them.
	 */
	private function newHeaders( array $times, string $sha1 ): array {
		$edits = [];
		foreach ( $times as $id => $timestamp ) {
			$edits[] = [ 'revid' => $id, 'timestamp' => $timestamp, 'sha1' => $sha1 ];
		}

		$prefix = self::QUERY . '&list=allrevisions&arvdir=newer&arvlimit=max&arvprop=ids%7Ctimestamp%7Csha1';
		return [ $prefix => json_encode( [ 'query' => [ 'allrevisions' => [ [
			'pageid' => 600,
			'ns' => 0,
			'title' => 'Sync page',
			'revisions' => $edits,
		] ] ] ] ) ];
	}

	private function getCheck( RemoteImportResult $result, string $name ): ?RemoteCheckResult {
		foreach ( $result->verification->checks as $check ) {
			if ( $check->name === $name ) {
				return $check;
			}
		}

		return null;
	}

	public function testVerificationComparesEditsOneByOne(): void {
		$result = $this->import( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '', [] );
		$verification = $result->verification;

		$this->assertSame( 2, $verification->revisionsImported );
		$this->assertSame( 2, $verification->revisionsExpected );

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertNotNull( $check );
		$this->assertSame( 2, $check->checked );
		$this->assertSame( 0, $check->problems );
		$this->assertSame( 0, $check->repaired );
		$this->assertSame( '', $check->error );
	}

	public function testVerificationFindsAnEditThatIsDifferent(): void {
		$this->import( [ 10 => '2020-01-01T00:00:00Z' ], '', [] );

		// The same edit with another time on the wiki, which is what an edit that was changed there looks like.
		$result = $this->import(
			[ 10 => '2020-01-01T00:00:00Z' ],
			'',
			$this->newHeaders( [ 10 => '2021-06-01T00:00:00Z' ], '' )
		);

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertNotNull( $check );
		$this->assertSame( 1, $check->checked );
		$this->assertSame( 1, $check->problems );
		$this->assertSame( [ 'Edit 10 was made at a different time' ], $check->examples );
	}

	public function testVerificationFindsAnEditWithDifferentText(): void {
		$this->import( [ 10 => '2020-01-01T00:00:00Z' ], '', [] );

		$result = $this->import(
			[ 10 => '2020-01-01T00:00:00Z' ],
			'',
			$this->newHeaders( [ 10 => '2020-01-01T00:00:00Z' ], sha1( 'Other' ) )
		);

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertNotNull( $check );
		$this->assertSame( [ 'Edit 10 has different text' ], $check->examples );
	}

	public function testVerificationPutsBackAnEditThatIsMissing(): void {
		$this->import( [ 10 => '2020-01-01T00:00:00Z' ], '', [] );

		// The wiki lists an edit that this wiki has not got, which is read on its own to be made.
		$overrides = $this->newHeaders( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '' );
		$overrides[self::QUERY . '&prop=revisions&revids=11'] = json_encode( [ 'query' => [ 'pages' => [ [
			'pageid' => 600,
			'ns' => 0,
			'title' => 'Sync page',
			'revisions' => [ [
				'revid' => 11,
				'timestamp' => '2020-01-02T00:00:00Z',
				'user' => 'RemoteWriter',
				'comment' => 'Edit 11',
				'slots' => [ 'main' => [ 'contentmodel' => 'wikitext', 'content' => 'Put back' ] ],
			] ],
		] ] ] ] );

		$result = $this->import( [ 10 => '2020-01-01T00:00:00Z' ], '', $overrides );

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertNotNull( $check );
		$this->assertSame( 2, $check->checked );
		$this->assertSame( 1, $check->repaired );
		$this->assertSame( 0, $check->problems );

		$map = $this->getServiceContainer()->getService( 'RequestImport.RemoteIdMap' );
		'@phan-var RemoteIdMap $map';
		$this->assertNotNull( $map->get( self::API, WikiMap::getCurrentWikiId(), RemoteIdType::Revision, 11 ) );
	}

	public function testVerificationTellsOfAnEditThatCannotBePutBack(): void {
		$this->import( [ 10 => '2020-01-01T00:00:00Z' ], '', [] );

		// Nothing answers for the edit that is missing, so it stays missing.
		$result = $this->import(
			[ 10 => '2020-01-01T00:00:00Z' ],
			'',
			$this->newHeaders( [ 10 => '2020-01-01T00:00:00Z', 12 => '2020-01-03T00:00:00Z' ], '' )
		);

		$check = $this->getCheck( $result, 'Edits' );
		$this->assertNotNull( $check );
		$this->assertSame( 2, $check->checked );
		$this->assertSame( 0, $check->repaired );
		$this->assertSame( 1, $check->problems );
		$this->assertSame( [ 'Edit 12 is not on this wiki, and could not be put back' ], $check->examples );
	}

	public function testVerificationCarriesOnFromWhereItStopped(): void {
		$this->import( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '', [] );

		$this->assertSame(
			'20200102000000',
			$this->getState()->get( self::API, WikiMap::getCurrentWikiId(), RemoteSyncKind::RevisionCheck )
		);

		$this->import( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '', [] );

		$headers = array_values( array_filter(
			$this->fetcher->requested,
			static fn ( string $url ): bool => str_contains( $url, 'arvprop=ids%7Ctimestamp%7Csha1' )
		) );

		$this->assertCount( 1, $headers );
		$this->assertStringContainsString( 'arvstart=2020-01-01T00%3A00%3A00Z', $headers[0] );
	}
}
