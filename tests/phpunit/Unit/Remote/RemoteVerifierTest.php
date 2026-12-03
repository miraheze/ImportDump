<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWiki\User\ExternalUserNames;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteCheckResult;
use Miraheze\RequestImport\Remote\RemoteExtrasChecker;
use Miraheze\RequestImport\Remote\RemoteFetcher;
use Miraheze\RequestImport\Remote\RemoteFileChecker;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteIdType;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Remote\RemoteRevisionChecker;
use Miraheze\RequestImport\Remote\RemoteUserChecker;
use Miraheze\RequestImport\Remote\RemoteVerification;
use Miraheze\RequestImport\Remote\RemoteVerifier;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use Miraheze\RequestImport\Remote\RemoteWikiInfo;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IReadableDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;
use function array_map;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteVerifier
 * @covers \Miraheze\RequestImport\Remote\RemoteCheckResult
 */
class RemoteVerifierTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	private RemoteExtrasChecker $extrasChecker;

	private RemoteFileChecker $fileChecker;

	private RemoteIdMap $idMap;

	private RemoteRevisionChecker $revisionChecker;

	private RemoteUserChecker $userChecker;

	private RemoteWikiClient $client;

	protected function setUp(): void {
		parent::setUp();

		$this->extrasChecker = $this->createMock( RemoteExtrasChecker::class );
		$this->fileChecker = $this->createMock( RemoteFileChecker::class );
		$this->idMap = $this->createMock( RemoteIdMap::class );
		$this->revisionChecker = $this->createMock( RemoteRevisionChecker::class );
		$this->userChecker = $this->createMock( RemoteUserChecker::class );
		$this->client = $this->createMock( RemoteWikiClient::class );

		$this->idMap->method( 'count' )->willReturnCallback(
			/**
			 * @param string $source @phan-unused-param
			 * @param string $target @phan-unused-param
			 */
			static fn ( string $source, string $target, RemoteIdType $type ): int => match ( $type ) {
				RemoteIdType::Revision => 5,
				RemoteIdType::Archive => 2,
				RemoteIdType::Page => 3,
				default => 0,
			}
		);
	}

	private function newVerifier( int $files ): RemoteVerifier {
		$builder = $this->createMock( SelectQueryBuilder::class );
		$builder->method( 'select' )->willReturnSelf();
		$builder->method( 'from' )->willReturnSelf();
		$builder->method( 'caller' )->willReturnSelf();
		$builder->method( 'fetchField' )->willReturn( (string)$files );

		$database = $this->createMock( IReadableDatabase::class );
		$database->method( 'newSelectQueryBuilder' )->willReturn( $builder );

		$provider = $this->createMock( IConnectionProvider::class );
		$provider->method( 'getReplicaDatabase' )->willReturn( $database );

		return new RemoteVerifier(
			$provider,
			$this->extrasChecker,
			$this->fileChecker,
			$this->idMap,
			$this->revisionChecker,
			$this->userChecker,
			$this->client
		);
	}

	private function newInfo(): RemoteWikiInfo {
		return new RemoteWikiInfo( self::API, 'Example', 'MediaWiki 1.43.0', 'en', '', '', 9, 8, 7, [], [] );
	}

	/** @param array<string, mixed> $options */
	private function newRemote( array $options ): RemoteRequest {
		return new RemoteRequest(
			0,
			self::API,
			'Example',
			'',
			'',
			9,
			8,
			7,
			RemoteImportOptions::fromArray( $options ),
			[]
		);
	}

	private function newResult( string $name ): RemoteCheckResult {
		return new RemoteCheckResult( $name, 1, 0, 0, [], '' );
	}

	private function useChecks(): void {
		$this->revisionChecker->method( 'check' )->willReturn( $this->newResult( 'Edits' ) );
		$this->fileChecker->method( 'check' )->willReturn( $this->newResult( 'File versions' ) );
		$this->extrasChecker->method( 'checkDeletedEdits' )->willReturn( $this->newResult( 'Deleted edits' ) );
		$this->extrasChecker->method( 'checkLogs' )->willReturn( $this->newResult( 'Log lines' ) );
		$this->extrasChecker->method( 'checkProtections' )->willReturn( $this->newResult( 'Protections' ) );
		$this->extrasChecker->method( 'checkInterwiki' )->willReturn( $this->newResult( 'Interwiki' ) );
	}

	private function verify( RemoteVerifier $verifier, RemoteRequest $remote ): RemoteVerification {
		return $verifier->verify(
			$this->createMock( RemoteFetcher::class ),
			$this->newInfo(),
			$remote,
			'targetwiki',
			false,
			$this->createMock( ExternalUserNames::class ),
			null
		);
	}

	/** @return list<string> */
	private function getNames( RemoteVerification $verification ): array {
		return array_map(
			static fn ( RemoteCheckResult $check ): string => $check->name,
			$verification->checks
		);
	}

	public function testEveryKindOfContentThatWasAskedForIsComparedInOrder(): void {
		$this->useChecks();
		$this->extrasChecker->method( 'checkAbuseFilters' )->willReturn( $this->newResult( 'Abuse filters' ) );
		$this->client->method( 'query' )->willReturn( [ 'query' => [ 'statistics' => [
			'edits' => 40,
			'pages' => 30,
			'images' => 20,
		] ] ] );

		$result = $this->verify( $this->newVerifier( 4 ), $this->newRemote( [
			'deleted' => true,
			'logs' => true,
			'protections' => true,
			'interwiki' => true,
			'abusefilters' => true,
		] ) );

		$this->assertSame( [
			'Edits',
			'Deleted edits',
			'File versions',
			'Log lines',
			'Protections',
			'Interwiki',
			'Abuse filters',
		], $this->getNames( $result ) );
		$this->assertSame( 40, $result->revisionsExpected );
		$this->assertSame( 7, $result->revisionsImported );
		$this->assertSame( 30, $result->pagesExpected );
		$this->assertSame( 3, $result->pagesImported );
		$this->assertSame( 20, $result->filesExpected );
		$this->assertSame( 4, $result->filesPresent );
		$this->assertSame( '', $result->error );
	}

	public function testOnlyEditsAndFilesAreComparedWhenNothingElseWasAskedFor(): void {
		$this->useChecks();
		$this->client->method( 'query' )->willReturn( [ 'query' => [ 'statistics' => [] ] ] );

		$result = $this->verify( $this->newVerifier( 0 ), $this->newRemote( [] ) );

		$this->assertSame( [ 'Edits', 'File versions' ], $this->getNames( $result ) );
		// What the wiki does not say is what it said when the request was made.
		$this->assertSame( 8, $result->revisionsExpected );
		$this->assertSame( 9, $result->pagesExpected );
		$this->assertSame( 7, $result->filesExpected );
	}

	public function testAbuseFiltersThatHaveNothingToCompareAreLeftOut(): void {
		$this->useChecks();
		$this->extrasChecker->method( 'checkAbuseFilters' )->willReturn( null );
		$this->client->method( 'query' )->willReturn( [ 'query' => [ 'statistics' => [] ] ] );

		$result = $this->verify( $this->newVerifier( 0 ), $this->newRemote( [ 'abusefilters' => true ] ) );

		$this->assertSame( [ 'Edits', 'File versions' ], $this->getNames( $result ) );
	}

	public function testCountsThatCannotBeReadAreToldOfAndTheComparisonsStillRun(): void {
		$this->useChecks();
		$this->client->method( 'query' )->willThrowException(
			new RemoteWikiException( PreflightProblemKind::Unreachable, 'No answer' )
		);

		$result = $this->verify( $this->newVerifier( 0 ), $this->newRemote( [] ) );

		$this->assertSame( PreflightProblemKind::Unreachable->value, $result->error );
		$this->assertSame( 8, $result->revisionsExpected );
		$this->assertSame( [ 'Edits', 'File versions' ], $this->getNames( $result ) );
	}

	public function testComparisonThatCannotBeMadeIsToldOfAndTheOthersStillRun(): void {
		$this->revisionChecker->method( 'check' )->willThrowException(
			new RemoteWikiException( PreflightProblemKind::RateLimited, 'Slow down' )
		);
		$this->fileChecker->method( 'check' )->willReturn( $this->newResult( 'File versions' ) );
		$this->extrasChecker->method( 'checkLogs' )->willThrowException(
			new RemoteWikiException( PreflightProblemKind::PermissionDenied, 'Not allowed' )
		);
		$this->client->method( 'query' )->willReturn( [ 'query' => [ 'statistics' => [] ] ] );

		$result = $this->verify( $this->newVerifier( 0 ), $this->newRemote( [ 'logs' => true ] ) );

		$checks = $result->checks;
		$this->assertSame( [ 'Edits', 'File versions', 'Log lines' ], $this->getNames( $result ) );
		$this->assertEquals(
			RemoteCheckResult::newFailed( 'Edits', PreflightProblemKind::RateLimited->value ),
			$checks[0]
		);
		$this->assertSame( 1, $checks[1]->checked );
		$this->assertEquals(
			RemoteCheckResult::newFailed( 'Log lines', PreflightProblemKind::PermissionDenied->value ),
			$checks[2]
		);
	}

	public function testFailedComparisonHasNothingCountedAndSaysWhy(): void {
		$failed = RemoteCheckResult::newFailed( 'Edits', 'unreachable' );

		$this->assertSame( 'Edits', $failed->name );
		$this->assertSame( 0, $failed->checked );
		$this->assertSame( 0, $failed->problems );
		$this->assertSame( 0, $failed->repaired );
		$this->assertSame( [], $failed->examples );
		$this->assertSame( 'unreachable', $failed->error );
	}
}
