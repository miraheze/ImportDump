<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Claim;

use MediaWiki\MainConfigNames;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Claim\StubAccounts;

/**
 * @group RequestImport
 * @group Database
 * @group medium
 * @covers \Miraheze\RequestImport\Claim\StubAccounts
 */
class StubAccountsTest extends MediaWikiIntegrationTestCase {

	private function newStubAccounts(): StubAccounts {
		$services = $this->getServiceContainer();
		return new StubAccounts(
			null,
			$services->getExtensionRegistry(),
			$services->getConnectionProvider(),
			$services->getUserNameUtils()
		);
	}

	private function setPassword( int $userId, string $password ): void {
		$this->getDb()->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_password' => $password ] )
			->where( [ 'user_id' => $userId ] )
			->caller( __METHOD__ )
			->execute();
	}

	public function testAccountWithoutAPasswordIsUnclaimed(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->setPassword( $user->getId(), '' );

		$accounts = $this->newStubAccounts();
		$this->assertTrue( $accounts->isUnclaimed( $user->getId(), $user->getName(), false ) );
		$this->assertTrue( $accounts->isUnclaimed( $user->getId(), $user->getName(), true ) );
	}

	public function testAccountWithAPasswordIsClaimed(): void {
		$user = $this->getMutableTestUser()->getUser();
		$this->setPassword( $user->getId(), ':pbkdf2:sha512:1:1:a:b' );

		$this->assertFalse( $this->newStubAccounts()->isUnclaimed( $user->getId(), $user->getName(), true ) );
	}

	public function testAccountThatDoesNotExistIsNotUnclaimed(): void {
		$this->assertFalse( $this->newStubAccounts()->isUnclaimed( 999999999, 'Nobody here', false ) );
	}

	public function testNameThatCanBeUsedCanBeTaken(): void {
		$this->assertTrue( $this->newStubAccounts()->canTakeName( 'Some imported user' ) );
	}

	public function testNameThatIsReservedCannotBeTaken(): void {
		$this->overrideConfigValue( MainConfigNames::ReservedUsernames, [ 'Reserved name' ] );

		$this->assertFalse( $this->newStubAccounts()->canTakeName( 'Reserved name' ) );
	}

	public function testNameThatCannotBeUsedCannotBeTaken(): void {
		$this->assertFalse( $this->newStubAccounts()->canTakeName( 'Name#with#hashes' ) );
	}

	public function testNameIsProtectedWithoutCentralAuth(): void {
		$user = $this->getMutableTestUser()->getUser();

		$this->assertTrue( $this->newStubAccounts()->protectName( $user, false ) );
	}

	public function testNameWithTheSuffixIsProtectedWithoutCentralAuth(): void {
		$user = $this->getMutableTestUser()->getUser();

		$this->assertTrue( $this->newStubAccounts()->protectName( $user, true ) );
	}
}
