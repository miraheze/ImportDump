<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Hooks;

use MediaWiki\Config\HashConfig;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Hooks\Handlers\Main;
use Miraheze\RequestImport\Request\RequestManager;
use Wikimedia\Rdbms\IConnectionProvider;

/** @covers \Miraheze\RequestImport\Hooks\Handlers\Main */
class MainHandlerTest extends MediaWikiUnitTestCase {

	private function newHandler( mixed $claimActor ): Main {
		return new Main(
			$this->createMock( IConnectionProvider::class ),
			new HashConfig( [ ConfigNames::ClaimActor => $claimActor ] )
		);
	}

	public function testTheUserThatGivesGroupsIsReserved(): void {
		$names = [];
		$this->newHandler( 'Import claim' )->onUserGetReservedNames( $names );

		$this->assertSame(
			[ RequestManager::EXTENSION_USER, RequestManager::STATUS_UPDATE_USER, 'Import claim' ],
			$names
		);
	}

	public function testNothingIsAddedWhenThereIsNoUserThatGivesGroups(): void {
		$names = [];
		$this->newHandler( '' )->onUserGetReservedNames( $names );

		$this->assertSame( [ RequestManager::EXTENSION_USER, RequestManager::STATUS_UPDATE_USER ], $names );
	}
}
