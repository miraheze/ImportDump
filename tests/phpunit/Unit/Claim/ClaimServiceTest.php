<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Claim;

use MediaWiki\RenameUser\RenameUserFactory;
use MediaWiki\Session\Session;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserNameUtils;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Claim\ClaimService;
use Miraheze\RequestImport\Claim\ClaimTarget;
use Miraheze\RequestImport\Claim\StubAccounts;
use Miraheze\RequestImport\Remote\RemoteFetcher;
use Miraheze\RequestImport\Remote\RemoteGroupGranter;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteUserReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Remote\RemoteWikiInfo;
use Psr\Log\NullLogger;
use StatusValue;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat;
use function intdiv;
use function strlen;
use function wfTimestamp;

/** @covers \Miraheze\RequestImport\Claim\ClaimService */
class ClaimServiceTest extends MediaWikiUnitTestCase {

	private const int NOW = 1_800_000_000;

	protected function setUp(): void {
		parent::setUp();
		ConvertibleTimestamp::setFakeTime( self::NOW );
	}

	private function newService( string $secret, RemoteWikiClient $client, WANObjectCache $cache ): ClaimService {
		return new ClaimService(
			null,
			$this->createNoopMock( IConnectionProvider::class ),
			$this->createNoopMock( RemoteGroupGranter::class ),
			$this->createNoopMock( RemoteIdMap::class ),
			new NullLogger(),
			$client,
			$this->createNoopMock( RemoteUserReader::class ),
			$this->createNoopMock( RenameUserFactory::class ),
			$secret,
			$this->createNoopMock( StubAccounts::class ),
			$this->createNoopMock( UserFactory::class ),
			$this->createNoopMock( UserNameUtils::class ),
			$cache
		);
	}

	private function newPlainService( string $secret ): ClaimService {
		return $this->newService(
			$secret,
			$this->createNoopMock( RemoteWikiClient::class ),
			$this->createNoopMock( WANObjectCache::class )
		);
	}

	private function newTarget( string $name, string $source ): ClaimTarget {
		$user = $this->createMock( User::class );
		$user->method( 'getName' )->willReturn( $name );

		return new ClaimTarget( $user, $source, 5 );
	}

	private function newSession( string $id ): Session {
		$session = $this->createMock( Session::class );
		$session->method( 'getId' )->willReturn( $id );
		return $session;
	}

	/**
	 * @param list<array<string, mixed>> $revisions Edits of the user page, the newest first.
	 * @param array<string, mixed> $extra More of the answer, such as the continuation.
	 * @param list<array<string, mixed>> &$asked Gets the parameters of each query that was made.
	 */
	private function newClient( array $revisions, array $extra, array &$asked ): RemoteWikiClient {
		$client = $this->createMock( RemoteWikiClient::class );
		$client->method( 'connect' )->willReturnCallback(
			static fn ( string $url ): RemoteWikiInfo =>
				new RemoteWikiInfo( $url, 'Test', 'MediaWiki 1.43.0', 'en', '', '', 1, 1, 0, [], [] )
		);
		$client->method( 'openReader' )->willReturn( $this->createNoopMock( RemoteFetcher::class ) );
		$client->method( 'query' )->willReturnCallback(
			// @phan-suppress-next-line PhanUnusedClosureParameter
			static function ( RemoteFetcher $fetcher, string $url, array $params ) use (
				$revisions,
				$extra,
				&$asked
			): array {
				$asked[] = $params;
				return [ 'query' => [ 'pages' => [ [ 'revisions' => $revisions ] ] ] ] + $extra;
			}
		);

		return $client;
	}

	/** @return array<string, mixed> */
	private function newEdit( string $user, int $id, string $text, int $secondsAgo ): array {
		return [
			'user' => $user,
			'userid' => $id,
			'timestamp' => wfTimestamp( TimestampFormat::ISO_8601, self::NOW - $secondsAgo ),
			'slots' => [ 'main' => [ 'content' => $text ] ],
		];
	}

	/**
	 * @param list<array<string, mixed>> $revisions
	 * @param array<string, mixed> $extra
	 * @param list<array<string, mixed>> &$asked
	 */
	private function verifyWith( array $revisions, array $extra, array &$asked, ?string $target ): StatusValue {
		$client = $this->newClient( $revisions, $extra, $asked );
		$cache = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
		$service = $this->newService( 'secret', $client, $cache );
		$user = $target ?? 'Alice';

		return $service->verify( $this->newTarget( $user, 'https://a.example/w/api.php' ), $this->newSession( 'one' ) );
	}

	private function getKey( StatusValue $status ): string {
		return $status->getMessages()[0]->getKey();
	}

	private function getToken( string $user ): string {
		return $this->newPlainService( 'secret' )->getCurrentToken(
			$this->newTarget( $user, 'https://a.example/w/api.php' ),
			$this->newSession( 'one' )
		);
	}

	public function testCodeIsOfTheAccountTheWikiTheVisitAndThePeriod(): void {
		$service = $this->newPlainService( 'secret' );
		$target = $this->newTarget( 'Alice', 'https://a.example/w/api.php' );
		$token = $service->generateToken( $target, $this->newSession( 'one' ), 7 );

		$this->assertSame( 24, strlen( $token ) );
		$this->assertSame( $token, $service->generateToken( $target, $this->newSession( 'one' ), 7 ) );
		$this->assertNotSame( $token, $service->generateToken( $target, $this->newSession( 'two' ), 7 ) );
		$this->assertNotSame( $token, $service->generateToken( $target, $this->newSession( 'one' ), 8 ) );
		$this->assertNotSame( $token, $service->generateToken(
			$this->newTarget( 'Bob', 'https://a.example/w/api.php' ),
			$this->newSession( 'one' ),
			7
		) );
		$this->assertNotSame( $token, $service->generateToken(
			$this->newTarget( 'Alice', 'https://b.example/w/api.php' ),
			$this->newSession( 'one' ),
			7
		) );
		$other = $this->newPlainService( 'other' );
		$this->assertNotSame( $token, $other->generateToken( $target, $this->newSession( 'one' ), 7 ) );
	}

	public function testCodeChangesEveryTenMinutes(): void {
		$service = $this->newPlainService( 'secret' );
		$target = $this->newTarget( 'Alice', 'https://a.example/w/api.php' );
		$session = $this->newSession( 'one' );
		$token = $service->getCurrentToken( $target, $session );

		ConvertibleTimestamp::setFakeTime( self::NOW + 600 );
		$this->assertNotSame( $token, $service->getCurrentToken( $target, $session ) );
		$this->assertSame(
			$token,
			$service->generateToken( $target, $session, intdiv( self::NOW, 600 ) )
		);
	}

	public function testEditPageIsOnTheImportedWiki(): void {
		$target = $this->newTarget( 'Alice B', 'https://a.example/w/api.php' );

		$this->assertSame(
			'https://a.example/w/index.php?title=User:Alice%20B&action=edit',
			$this->newPlainService( 'secret' )->getRemoteUrl( $target )
		);
	}

	public function testAccountWithTheSuffixIsOfTheNameWithoutIt(): void {
		$target = $this->newTarget( 'Alice@conflict', 'https://a.example/w/api.php' );
		$service = $this->newPlainService( 'secret' );

		$this->assertSame( 'Alice', $service->getRemoteName( $target ) );
		$this->assertSame(
			'https://a.example/w/index.php?title=User:Alice&action=edit',
			$service->getRemoteUrl( $target )
		);
	}

	public function testCodeInTheTextOfThePageByTheUserPasses(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$result = $this->verifyWith( [ $this->newEdit( 'Alice', 5, "Hi $token", 60 ) ], [], $asked, null );

		$this->assertTrue( $result->isGood() );
		$this->assertSame( 'User:Alice', $asked[0]['titles'] );
		$this->assertSame( 50, $asked[0]['rvlimit'] );
	}

	public function testCodeIsReadWithoutTheSuffixOfTheAccount(): void {
		$asked = [];
		$token = $this->getToken( 'Alice@conflict' );
		$result = $this->verifyWith(
			[ $this->newEdit( 'Alice', 5, "Hi $token", 60 ) ],
			[],
			$asked,
			'Alice@conflict'
		);

		$this->assertTrue( $result->isGood() );
		$this->assertSame( 'User:Alice', $asked[0]['titles'] );
	}

	public function testCodeOfTheEditSummaryAloneDoesNotPass(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$edit = $this->newEdit( 'Alice', 5, 'Hello', 60 );
		$edit['comment'] = "Undo revision 7 by [[Special:Contributions/X$token|X$token]]";

		$result = $this->verifyWith( [ $edit ], [], $asked, null );

		$this->assertFalse( $result->isGood() );
		$this->assertSame( 'requestimport-claim-token-no-token', $this->getKey( $result ) );
	}

	public function testCodeThatSomeoneElsePutOnThePageBeforeTheUserDoesNotPass(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );

		// Alice undoes the removal by Mallory, which brings back the code that Mallory put there.
		$result = $this->verifyWith( [
			$this->newEdit( 'Alice', 5, "Hi <!-- $token -->", 60 ),
			$this->newEdit( 'Mallory', 9, 'Hi', 120 ),
			$this->newEdit( 'Mallory', 9, "Hi <!-- $token -->", 300 ),
		], [], $asked, null );

		$this->assertFalse( $result->isGood() );
		$this->assertSame( 'requestimport-claim-token-planted', $this->getKey( $result ) );
	}

	public function testLatestEditBySomeoneElseDoesNotPass(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$result = $this->verifyWith( [ $this->newEdit( 'Mallory', 9, "Hi $token", 60 ) ], [], $asked, null );

		$this->assertSame( 'requestimport-claim-token-planted', $this->getKey( $result ) );
	}

	public function testEarlierEditsOfTheUserAreFine(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$result = $this->verifyWith( [
			$this->newEdit( 'Alice', 5, "Hi $token", 60 ),
			$this->newEdit( 'Alice', 5, 'Hello', 120 ),
			$this->newEdit( 'Mallory', 9, 'Spam', 180 ),
		], [], $asked, null );

		$this->assertTrue( $result->isGood() );
	}

	public function testCodeOfTheCodeBeforeTheCurrentOneStillPasses(): void {
		$asked = [];
		$service = $this->newPlainService( 'secret' );
		$token = $service->generateToken(
			$this->newTarget( 'Alice', 'https://a.example/w/api.php' ),
			$this->newSession( 'one' ),
			intdiv( self::NOW, 600 ) - 1
		);

		$result = $this->verifyWith( [ $this->newEdit( 'Alice', 5, "Hi $token", 60 ) ], [], $asked, null );

		$this->assertTrue( $result->isGood() );
	}

	public function testEditsThatAreHiddenCannotBeChecked(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$hidden = [
			'user' => 'Mallory',
			'userid' => 9,
			'timestamp' => wfTimestamp( TimestampFormat::ISO_8601, self::NOW - 120 ),
			'slots' => [ 'main' => [ 'texthidden' => true ] ],
		];

		$result = $this->verifyWith(
			[ $this->newEdit( 'Alice', 5, "Hi $token", 60 ), $hidden ],
			[],
			$asked,
			null
		);

		$this->assertFalse( $result->isGood() );
		$this->assertSame( 'requestimport-claim-token-unchecked', $this->getKey( $result ) );
	}

	public function testPageWithMoreEditsThanAreReadCannotBeChecked(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$result = $this->verifyWith(
			[ $this->newEdit( 'Alice', 5, "Hi $token", 60 ) ],
			[ 'continue' => [ 'rvcontinue' => 'x' ] ],
			$asked,
			null
		);

		$this->assertFalse( $result->isGood() );
		$this->assertSame( 'requestimport-claim-token-unchecked', $this->getKey( $result ) );
	}

	public function testEditThatIsTooOldDoesNotPass(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$result = $this->verifyWith( [ $this->newEdit( 'Alice', 5, "Hi $token", 15 * 60 ) ], [], $asked, null );

		$this->assertFalse( $result->isGood() );
		$this->assertSame( 'requestimport-claim-token-no-recent-edit', $this->getKey( $result ) );
	}

	public function testUserThatWasRenamedOrRemovedDoesNotPass(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$result = $this->verifyWith( [ $this->newEdit( 'Alice', 6, "Hi $token", 60 ) ], [], $asked, null );

		$this->assertFalse( $result->isGood() );
		$this->assertSame( 'requestimport-claim-token-wrong-account', $this->getKey( $result ) );
	}

	public function testPageWithoutTheCodeDoesNotPass(): void {
		$asked = [];
		$result = $this->verifyWith( [ $this->newEdit( 'Alice', 5, 'Hi', 60 ) ], [], $asked, null );

		$this->assertSame( 'requestimport-claim-token-no-token', $this->getKey( $result ) );
	}

	public function testWhatWasCheckedIsKeptForTheVisit(): void {
		$asked = [];
		$token = $this->getToken( 'Alice' );
		$client = $this->newClient( [ $this->newEdit( 'Alice', 5, "Hi $token", 60 ) ], [], $asked );
		$service = $this->newService( 'secret', $client, new WANObjectCache( [ 'cache' => new HashBagOStuff() ] ) );
		$target = $this->newTarget( 'Alice', 'https://a.example/w/api.php' );

		$this->assertTrue( $service->verify( $target, $this->newSession( 'one' ) )->isGood() );
		// @phan-suppress-next-line PhanPluginDuplicateAdjacentStatement
		$this->assertTrue( $service->verify( $target, $this->newSession( 'one' ) )->isGood() );
		$this->assertCount( 1, $asked );

		// Another visit has to show it again.
		$this->assertFalse( $service->verify( $target, $this->newSession( 'two' ) )->isGood() );
		$this->assertCount( 2, $asked );
	}
}
