<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Hooks;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Hooks\Handlers\Main;
use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\IConnectionProvider;

/** @covers \Miraheze\RequestImport\Hooks\Handlers\Main */
class MainHandlerTest extends MediaWikiUnitTestCase {

	public function testTheUsersOfTheExtensionAreReserved(): void {
		$names = [];
		( new Main( $this->createMock( IConnectionProvider::class ) ) )->onUserGetReservedNames( $names );

		$this->assertSame(
			[
				RequestManager::EXTENSION_USER,
				RequestManager::STATUS_UPDATE_USER,
				'msg:requestimport-claim-actor',
			],
			$names
		);
	}
}
