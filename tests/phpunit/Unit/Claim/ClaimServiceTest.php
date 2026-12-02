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
use Miraheze\RequestImport\Remote\RemoteGroupGranter;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteUserReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Psr\Log\NullLogger;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use function strlen;

/** @covers \Miraheze\RequestImport\Claim\ClaimService */
class ClaimServiceTest extends MediaWikiUnitTestCase {

	private function newService( string $secret ): ClaimService {
		return new ClaimService(
			null,
			$this->createNoopMock( IConnectionProvider::class ),
			$this->createNoopMock( RemoteGroupGranter::class ),
			$this->createNoopMock( RemoteIdMap::class ),
			new NullLogger(),
			$this->createNoopMock( RemoteWikiClient::class ),
			$this->createNoopMock( RemoteUserReader::class ),
			$this->createNoopMock( RenameUserFactory::class ),
			$secret,
			$this->createNoopMock( StubAccounts::class ),
			$this->createNoopMock( UserFactory::class ),
			$this->createNoopMock( UserNameUtils::class ),
			$this->createNoopMock( WANObjectCache::class )
		);
	}

	private function newTarget( string $name, string $source ): ClaimTarget {
		$user = $this->createMock( User::class );
		$user->method( 'getName' )->willReturn( $name );
		$user->method( 'getText' )->willReturn( $name );

		return new ClaimTarget( $user, $source, 5 );
	}

	private function newSession( string $id ): Session {
		$session = $this->createMock( Session::class );
		$session->method( 'getId' )->willReturn( $id );
		return $session;
	}

	public function testCodeIsOfTheAccountTheWikiAndTheVisit(): void {
		$service = $this->newService( 'secret' );
		$target = $this->newTarget( 'Alice', 'https://a.example/w/api.php' );
		$token = $service->generateToken( $target, $this->newSession( 'one' ) );

		$this->assertSame( 24, strlen( $token ) );
		$this->assertSame( $token, $service->generateToken( $target, $this->newSession( 'one' ) ) );
		$this->assertNotSame( $token, $service->generateToken( $target, $this->newSession( 'two' ) ) );
		$this->assertNotSame( $token, $service->generateToken(
			$this->newTarget( 'Bob', 'https://a.example/w/api.php' ),
			$this->newSession( 'one' )
		) );
		$this->assertNotSame( $token, $service->generateToken(
			$this->newTarget( 'Alice', 'https://b.example/w/api.php' ),
			$this->newSession( 'one' )
		) );
		$other = $this->newService( 'other' );
		$this->assertNotSame( $token, $other->generateToken( $target, $this->newSession( 'one' ) ) );
	}

	public function testEditPageIsOnTheImportedWiki(): void {
		$target = $this->newTarget( 'Alice B', 'https://a.example/w/api.php' );

		$this->assertSame(
			'https://a.example/w/index.php?title=User:Alice%20B&action=edit',
			$this->newService( 'secret' )->getRemoteUrl( $target )
		);
	}
}
