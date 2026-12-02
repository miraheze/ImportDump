<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteBlock;
use Miraheze\RequestImport\Remote\RemoteUser;
use Miraheze\RequestImport\Remote\RemoteUserReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use function array_keys;
use function iterator_to_array;
use function json_encode;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteBlock
 * @covers \Miraheze\RequestImport\Remote\RemoteUser
 * @covers \Miraheze\RequestImport\Remote\RemoteUserReader
 */
class RemoteUserReaderTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	public function testUsersAreReadWithWhenTheyRegisteredWhatTheyEditedAndTheirGroups(): void {
		$fetcher = new FakeRemoteFetcher( [
			self::API . '?action=query&format=json&formatversion=2&list=users&ususers=Alice%7CBob%7CMissing%7CHidden'
				. '&usprop=registration%7Ceditcount%7Cgroupmemberships' => json_encode( [
					'query' => [ 'users' => [
						[
							'userid' => 5,
							'name' => 'Alice',
							'registration' => '2020-01-02T03:04:05Z',
							'editcount' => 12,
							'groupmemberships' => [
								[ 'group' => 'sysop', 'expiry' => 'infinity' ],
								[ 'group' => 'bot', 'expiry' => '2030-01-01T00:00:00Z' ],
							],
						],
						[ 'userid' => 6, 'name' => 'Bob', 'registration' => null, 'editcount' => -3 ],
						[ 'name' => 'Missing', 'missing' => true ],
						[ 'userid' => 8, 'name' => 'Hidden', 'hidden' => true ],
					] ],
				] ),
		] );

		$users = new RemoteUserReader( new RemoteWikiClient( $fetcher ) )
			->lookupUsers( $fetcher, self::API, [ 'Alice', 'Bob', 'Missing', 'Hidden' ] );

		$this->assertSame( [ 'Alice', 'Bob' ], array_keys( $users ) );
		$this->assertEquals( new RemoteUser( 5, 'Alice', '2020-01-02T03:04:05Z', 12, [ 'sysop' ] ), $users['Alice'] );
		$this->assertEquals( new RemoteUser( 6, 'Bob', '', 0, [] ), $users['Bob'] );
	}

	public function testNamesAreReadByTheirIds(): void {
		$fetcher = new FakeRemoteFetcher( [
			self::API . '?action=query&format=json&formatversion=2&list=users&ususerids=5%7C6%7C7'
				=> json_encode( [
					'query' => [ 'users' => [
						[ 'userid' => 5, 'name' => 'Alicia' ],
						[ 'userid' => 7, 'name' => 'Hidden', 'hidden' => true ],
						[ 'userid' => 6, 'missing' => true ],
					] ],
				] ),
		] );

		$this->assertSame(
			[ 5 => 'Alicia' ],
			new RemoteUserReader( new RemoteWikiClient( $fetcher ) )->lookupNames( $fetcher, self::API, [ 5, 6, 7 ] )
		);
	}

	public function testGroupsAreReadWithTheirMembers(): void {
		$base = self::API . '?action=query&format=json&formatversion=2';
		$fetcher = new FakeRemoteFetcher( [
			$base . '&meta=siteinfo&siprop=usergroups' => json_encode( [
				'query' => [ 'usergroups' => [ [ 'name' => 'sysop' ], [ 'name' => 'bot' ], [ 'rights' => [] ] ] ],
			] ),
			// An address is matched by its start, so the one that goes on has to come first.
			$base . '&list=allusers&augroup=sysop&aulimit=50&aufrom=Bob&continue=-%7C%7C' => json_encode( [
				'query' => [ 'allusers' => [ [ 'userid' => 6, 'name' => 'Bob' ] ] ],
			] ),
			$base . '&list=allusers&augroup=sysop&aulimit=50' => json_encode( [
				'continue' => [ 'aufrom' => 'Bob', 'continue' => '-||' ],
				'query' => [ 'allusers' => [ [ 'userid' => 5, 'name' => 'Alice' ] ] ],
			] ),
		] );

		$reader = new RemoteUserReader( new RemoteWikiClient( $fetcher ) );

		$this->assertSame( [ 'sysop', 'bot' ], $reader->readGroupNames( $fetcher, self::API ) );
		$this->assertSame(
			[ [ 'Alice' ], [ 'Bob' ] ],
			iterator_to_array( $reader->readGroupMembers( $fetcher, self::API, 'sysop' ), false )
		);
	}

	public function testBlocksOfUsersAddressesAndPartsOfTheWikiAreRead(): void {
		$fetcher = new FakeRemoteFetcher( [
			self::API . '?action=query&format=json&formatversion=2&list=blocks&bklimit=500'
				. '&bkprop=user%7Cuserid%7Cby%7Ctimestamp%7Cexpiry%7Creason%7Crange%7Cflags%7Crestrictions'
				=> json_encode( [
					'query' => [ 'blocks' => [
						[
							'userid' => 5,
							'user' => 'Alice',
							'by' => 'Admin',
							'timestamp' => '2024-01-01T00:00:00Z',
							'expiry' => 'infinity',
							'reason' => 'Spam',
							'nocreate' => true,
							'allowusertalk' => true,
							'hidden' => false,
						],
						[
							'user' => '192.0.2.0/24',
							'by' => 'Admin',
							'timestamp' => 'x',
							'expiry' => 'infinity',
							'anononly' => true,
						],
						[
							'userid' => 7,
							'user' => 'Eve',
							'by' => 'Admin',
							'timestamp' => 'x',
							'expiry' => 'infinity',
							'partial' => true,
							'restrictions' => [
								'pages' => [ [ 'id' => 3, 'ns' => 0, 'title' => 'Main Page' ] ],
								'namespaces' => [ 4 ],
								'actions' => [ 'upload' ],
							],
						],
						[ 'user' => '192.0.2.9', 'timestamp' => 'x', 'expiry' => 'infinity', 'automatic' => true ],
					] ],
				] ),
		] );

		$batches = iterator_to_array(
			new RemoteUserReader( new RemoteWikiClient( $fetcher ) )->readBlocks( $fetcher, self::API ),
			false
		);

		$this->assertSame( 1, $batches[0]['skipped'] );
		$this->assertCount( 3, $batches[0]['blocks'] );

		[ $user, $range, $partial ] = $batches[0]['blocks'];
		$this->assertInstanceOf( RemoteBlock::class, $user );
		$this->assertSame( 5, $user->userId );
		$this->assertTrue( $user->noCreate );
		$this->assertTrue( $user->allowUserTalk );
		$this->assertFalse( $user->hidden );
		$this->assertFalse( $user->partial );

		$this->assertSame( 0, $range->userId );
		$this->assertSame( '192.0.2.0/24', $range->target );
		$this->assertTrue( $range->anonOnly );

		$this->assertTrue( $partial->partial );
		$this->assertSame( [ [ 'ns' => 0, 'title' => 'Main Page' ] ], $partial->pages );
		$this->assertSame( [ 4 ], $partial->namespaces );
		$this->assertSame( [ 'upload' ], $partial->actions );
	}
}
