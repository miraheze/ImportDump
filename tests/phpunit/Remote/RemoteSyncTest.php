<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\MainConfigNames;
use MediaWiki\WikiMap\WikiMap;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\RemoteFileReader;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteImportResult;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Remote\RemoteSyncKind;
use Miraheze\RequestImport\Remote\RemoteSyncState;
use Miraheze\RequestImport\Remote\RemoteVerifier;
use Miraheze\RequestImport\Remote\RemoteWikiInfo;
use Miraheze\RequestImport\Tests\Unit\Remote\FakeRemoteFetcher;
use function array_filter;
use function array_values;
use function count;
use function json_encode;
use function str_contains;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Remote\RemoteImporter
 * @covers \Miraheze\RequestImport\Remote\RemoteSyncState
 * @covers \Miraheze\RequestImport\Remote\RemoteVerifier
 * @covers \Miraheze\RequestImport\Remote\RemoteIdMap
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

	/** @param array<int, string> $revisions The time of each edit, by its ID. */
	private function import( array $revisions, string $sha1 ): RemoteImportResult {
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

		$checked = [];
		foreach ( $revisions as $id => $timestamp ) {
			$checked[] = [ 'revid' => $id, 'timestamp' => $timestamp ];
		}

		$this->fetcher = new FakeRemoteFetcher( [
			self::QUERY . '&list=allimages' => json_encode( [ 'query' => [ 'allimages' => [] ] ] ),
			self::QUERY . '&list=logevents' => json_encode( [ 'query' => [ 'logevents' => [] ] ] ),
			self::QUERY . '&list=allrevisions' => json_encode( [ 'query' => [ 'allrevisions' => [ [
				'pageid' => 600,
				'ns' => 0,
				'title' => 'Sync page',
				'revisions' => $edits,
			] ] ] ] ),
			self::QUERY . '&prop=revisions' => json_encode( [ 'query' => [ 'pages' => [ [
				'pageid' => 600,
				'revisions' => $checked,
			] ] ] ] ),
			self::QUERY . '&meta=siteinfo' => json_encode( [ 'query' => $sites ] ),
		] );

		$this->useFetcher( $this->fetcher );

		$importer = $this->getServiceContainer()->getService( 'RequestImport.RemoteImporter' );
		'@phan-var RemoteImporter $importer';

		$count = count( $revisions );
		$remote = new RemoteRequest( 0, self::API, 'Example', '', '', 1, $count, 0, RemoteImportOptions::none() );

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
			static fn ( string $url ): bool => str_contains( $url, 'list=allrevisions' )
		) );
	}

	private function getState(): RemoteSyncState {
		return new RemoteSyncState( $this->getServiceContainer()->getConnectionProvider() );
	}

	public function testFirstImportReadsEverythingAndRemembersHowFarItGot(): void {
		$result = $this->import( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '' );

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
		$this->import( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '' );
		$result = $this->import(
			[ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z', 12 => '2020-01-05T00:00:00Z' ],
			''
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
		$this->import( [ 10 => '2020-01-01T00:00:00Z' ], '' );
		$result = $this->import( [ 10 => '2020-01-01T00:00:00Z' ], '' );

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

	public function testVerificationComparesEditsOneByOne(): void {
		$result = $this->import( [ 10 => '2020-01-01T00:00:00Z', 11 => '2020-01-02T00:00:00Z' ], '' );
		$verification = $result->verification;

		$this->assertSame( 2, $verification->revisionsImported );
		$this->assertSame( 2, $verification->revisionsExpected );
		$this->assertSame( 2, $verification->sampled );
		$this->assertSame( 2, $verification->matched );
		$this->assertSame( [], $verification->mismatches );
	}

	public function testVerificationFindsAnEditThatIsDifferent(): void {
		$this->import( [ 10 => '2020-01-01T00:00:00Z' ], '' );

		// The same edit with another time on the wiki, which is what an edit that was changed there looks like.
		$this->useFetcher( new FakeRemoteFetcher( [
			self::QUERY . '&list=allimages' => json_encode( [ 'query' => [ 'allimages' => [] ] ] ),
			self::QUERY . '&prop=revisions' => json_encode( [ 'query' => [ 'pages' => [ [
				'revisions' => [ [ 'revid' => 10, 'timestamp' => '2021-06-01T00:00:00Z' ] ],
			] ] ] ] ),
			self::QUERY . '&meta=siteinfo&siprop=statistics' => json_encode( [ 'query' => [
				'statistics' => [ 'pages' => 1, 'edits' => 1, 'images' => 0 ],
			] ] ),
		] ) );

		$services = $this->getServiceContainer();
		$client = $services->getService( 'RequestImport.RemoteWikiClient' );
		$idMap = $services->getService( 'RequestImport.RemoteIdMap' );
		$fetcher = $services->getService( 'RequestImport.RemoteFetcher' );
		$verifier = new RemoteVerifier(
			$services->getConnectionProvider(),
			new RemoteFileReader( $client ),
			$idMap,
			$client,
			$services->getRevisionStore()
		);

		$info = new RemoteWikiInfo( self::API, 'Example', 'MediaWiki 1.43.0', 'en', '', '', 1, 1, 0, [], [] );
		$verification = $verifier->verify( $fetcher, $info, self::API, WikiMap::getCurrentWikiId() );

		$this->assertSame( 1, $verification->sampled );
		$this->assertSame( 0, $verification->matched );
		$this->assertSame( [ 'Edit 10 was made at a different time' ], $verification->mismatches );
	}
}
