<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWiki\HookContainer\HookContainer;
use MediaWiki\Title\NamespaceInfo;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Hooks\HookRunner;
use Miraheze\RequestImport\Remote\RemoteTargetPreparer;
use function array_keys;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteTargetPreparer
 */
class RemoteTargetPreparerTest extends MediaWikiUnitTestCase {

	private const NAMESPACES = [
		0 => [ 'name' => '', 'canonical' => '', 'content' => true ],
		4 => [ 'name' => 'Project', 'canonical' => 'Project', 'content' => false ],
		3000 => [ 'name' => 'Guide', 'canonical' => '', 'content' => true ],
		3001 => [ 'name' => 'Guide talk', 'canonical' => '', 'content' => false ],
	];

	private function newPreparer( HookContainer $container ): RemoteTargetPreparer {
		$namespaceInfo = $this->createNoOpMock( NamespaceInfo::class, [ 'exists' ] );
		$namespaceInfo->method( 'exists' )->willReturnCallback(
			static fn ( int $id ): bool => $id < 100
		);

		return new RemoteTargetPreparer( new HookRunner( $container ), $namespaceInfo );
	}

	public function testOnlyNamespacesThisWikiLacksAreMissing(): void {
		$preparer = $this->newPreparer( $this->createNoOpMock( HookContainer::class ) );

		$this->assertSame( [ 3000, 3001 ], array_keys( $preparer->findMissing( self::NAMESPACES ) ) );
	}

	public function testNothingIsAskedForWhenNothingIsMissing(): void {
		$container = $this->createMock( HookContainer::class );
		$container->expects( $this->never() )->method( 'run' );

		$preparer = $this->newPreparer( $container );
		$this->assertSame( [], $preparer->createNamespaces( 'examplewiki', [ 4 => self::NAMESPACES[4] ] ) );
	}

	public function testHookIsGivenTheMissingNamespacesAndSaysWhatItMade(): void {
		$container = $this->createMock( HookContainer::class );
		$container->expects( $this->once() )
			->method( 'run' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( 'RequestImportCreateNamespaces', $this->callback(
				static fn ( array $args ): bool => $args[0] === 'examplewiki' &&
					array_keys( $args[1] ) === [ 3000, 3001 ]
			) )
			->willReturn( true );

		// A handler adds to the list that it is given, which a mock cannot, so nothing is made here.
		$preparer = $this->newPreparer( $container );
		$this->assertSame( [], $preparer->createNamespaces( 'examplewiki', self::NAMESPACES ) );
	}

	public function testWikiIsNotEmptyUnlessAHandlerSaysSo(): void {
		$container = $this->createMock( HookContainer::class );
		$container->method( 'run' )->willReturn( true );

		$this->assertFalse( $this->newPreparer( $container )->isEmpty( 'examplewiki' ) );
	}
}
