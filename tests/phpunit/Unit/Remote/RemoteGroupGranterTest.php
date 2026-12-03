<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWiki\Config\HashConfig;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Permissions\GroupPermissionsLookup;
use MediaWiki\User\UserGroupManager;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Hooks\HookRunner;
use Miraheze\RequestImport\Remote\RemoteGroupGranter;
use function array_keys;
use function array_merge;

/** @covers \Miraheze\RequestImport\Remote\RemoteGroupGranter */
class RemoteGroupGranterTest extends MediaWikiUnitTestCase {

	/**
	 * @param string $mode
	 * @param list<string> $allowed
	 * @param list<string> $privileged
	 * @param array<string, mixed> $extra
	 */
	private function newGranter(
		string $mode,
		array $allowed,
		array $privileged,
		array $extra
	): RemoteGroupGranter {
		$permissions = [
			'bot' => [ 'bot' ],
			'sysop' => [ 'delete', 'editinterface' ],
			'bureaucrat' => [ 'userrights' ],
			'rollbacker' => [ 'rollback' ],
			'oversight' => [ 'hideuser' ],
			'importer' => [ 'import' ],
			'jsadmin' => [ 'editsitejs', 'hideuser' ],
			'gadgeteer' => [ 'gadgets-edit' ],
			'gadgetdefiner' => [ 'gadgets-definition-edit' ],
			'wikimanager' => [ 'managewiki-permissions' ],
			'groupadder' => [ 'rollback' ],
			'selfadder' => [ 'rollback' ],
			'groupremover' => [ 'rollback' ],
		];

		$lookup = $this->createMock( GroupPermissionsLookup::class );
		$lookup->method( 'getGroupPermissions' )->willReturnCallback(
			static fn ( array $groups ): array => $permissions[$groups[0]] ?? []
		);

		$manager = $this->createMock( UserGroupManager::class );
		$manager->method( 'listAllGroups' )->willReturn( array_merge( array_keys( $permissions ), [ 'user' ] ) );
		$manager->method( 'listAllImplicitGroups' )->willReturn( [ '*', 'user' ] );

		return new RemoteGroupGranter(
			new HashConfig( $extra ),
			$lookup,
			$this->createMock( HookRunner::class ),
			new ServiceOptions( RemoteGroupGranter::CONSTRUCTOR_OPTIONS, new HashConfig( [
				ConfigNames::Groups => $allowed,
				ConfigNames::GroupsMode => $mode,
				ConfigNames::PrivilegedGroups => $privileged,
				ConfigNames::RestrictedRights => [
					'editinterface',
					'editsitejs',
					'gadgets-definition-edit',
					'gadgets-edit',
					'hideuser',
					'import',
					'managewiki-permissions',
					'userrights',
				],
			] ) ),
			$manager
		);
	}

	public function testOnlyGroupsThatAreAllowedAndSafeAreGiven(): void {
		$groups = [ 'bot', 'sysop', 'bureaucrat', 'user', 'missing', 'oversight' ];
		$granter = $this->newGranter( 'claim', $groups, [], [] );

		$this->assertSame(
			[ 'bot' ],
			$granter->filter( [ 'bot', 'sysop', 'bureaucrat', 'user', 'rollbacker', 'oversight', 'x' ] )
		);
	}

	public function testGroupWithARestrictedRightNeedsToBeOptedInAndTakenOver(): void {
		$groups = [ 'bot', 'oversight', 'importer' ];

		$this->assertSame(
			[ 'bot', 'oversight' ],
			$this->newGranter( 'claim', $groups, [ 'oversight' ], [] )->filter( $groups )
		);
		$this->assertSame( [ 'bot' ], $this->newGranter( 'import', $groups, [ 'oversight' ], [] )->filter( $groups ) );
	}

	public function testGroupThatCanChangeTheSiteNeedsToBeOptedInAndTakenOver(): void {
		$groups = [ 'bureaucrat', 'sysop', 'jsadmin', 'gadgeteer', 'gadgetdefiner', 'wikimanager' ];

		$this->assertSame( [], $this->newGranter( 'claim', $groups, [], [] )->filter( $groups ) );
		$this->assertSame( [], $this->newGranter( 'import', $groups, $groups, [] )->filter( $groups ) );
		$this->assertSame( $groups, $this->newGranter( 'claim', $groups, $groups, [] )->filter( $groups ) );
	}

	public function testGroupThatCanGiveOrTakeGroupsNeedsToBeOptedInAndTakenOver(): void {
		$groups = [ 'groupadder', 'selfadder', 'groupremover', 'rollbacker' ];
		$extra = [
			'AddGroups' => [ 'groupadder' => [ 'rollbacker' ] ],
			'GroupsAddToSelf' => [ 'selfadder' => [ 'bot' ] ],
			'RemoveGroups' => [ 'groupremover' => [ 'rollbacker' ], 'rollbacker' => [] ],
		];

		$this->assertSame( [ 'rollbacker' ], $this->newGranter( 'claim', $groups, [], $extra )->filter( $groups ) );
		$this->assertSame(
			[ 'rollbacker' ],
			$this->newGranter( 'import', $groups, $groups, $extra )->filter( $groups )
		);
		$this->assertSame(
			[ 'groupadder', 'rollbacker' ],
			$this->newGranter( 'claim', $groups, [ 'groupadder' ], $extra )->filter( $groups )
		);
	}

	public function testGroupsThatManageWikiDoesNotAllowAreLeftOut(): void {
		$granter = $this->newGranter( 'claim', [ 'bot', 'rollbacker', 'oversight' ], [ 'oversight' ], [
			'ManageWikiPermissionsDisallowedGroups' => [ 'bot' ],
			'ManageWikiPermissionsDisallowedRights' => [ 'hideuser' ],
		] );

		$this->assertSame( [ 'rollbacker' ], $granter->filter( [ 'bot', 'rollbacker', 'oversight' ] ) );
	}

	public function testNothingIsGivenWithoutAMode(): void {
		$granter = $this->newGranter( 'none', [ 'bot' ], [], [] );

		$this->assertSame( 'none', $granter->getMode() );
		$this->assertSame( [], $granter->filter( [ 'bot' ] ) );
	}

	public function testAModeThatIsNotKnownIsNone(): void {
		$this->assertSame( 'none', $this->newGranter( 'everything', [ 'bot' ], [], [] )->getMode() );
		$this->assertSame( 'import', $this->newGranter( 'import', [ 'bot' ], [], [] )->getMode() );
	}
}
