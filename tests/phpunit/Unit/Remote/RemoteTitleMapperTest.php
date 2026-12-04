<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteTitleMapper;
use function in_array;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteTitleMapper
 */
class RemoteTitleMapperTest extends MediaWikiUnitTestCase {

	private const array NAMESPACES = [
		0 => [ 'name' => '', 'canonical' => '', 'content' => true ],
		12 => [ 'name' => 'Help', 'canonical' => 'Help', 'content' => false ],
		3000 => [ 'name' => 'Lore', 'canonical' => 'Lore', 'content' => false ],
	];

	/** @param list<int> $existing */
	private function newMapper( array $existing, int $expectedNamespace, string $expectedTitle ): RemoteTitleMapper {
		$namespaceInfo = $this->createMock( NamespaceInfo::class );
		$namespaceInfo->method( 'exists' )->willReturnCallback(
			static fn ( int $id ): bool => in_array( $id, $existing, true )
		);

		$title = $this->createMock( Title::class );
		$factory = $this->createMock( TitleFactory::class );
		$factory->expects( $this->once() )
			->method( 'makeTitleSafe' )
			// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
			->with( $expectedNamespace, $expectedTitle )
			->willReturn( $title );

		return new RemoteTitleMapper( $namespaceInfo, $factory );
	}

	public function testNamespaceThatExistsKeepsItsId(): void {
		$mapper = $this->newMapper( [ 0, 12 ], 12, 'Page' );

		$this->assertNotNull( $mapper->map( 12, 'Help:Page', self::NAMESPACES ) );
	}

	public function testMainNamespaceKeepsTheWholeTitle(): void {
		$mapper = $this->newMapper( [ 0 ], 0, 'Some: page' );

		$this->assertNotNull( $mapper->map( 0, 'Some: page', self::NAMESPACES ) );
	}

	public function testNamespaceThatIsMissingMovesTheTitleToTheMainNamespace(): void {
		$mapper = $this->newMapper( [ 0, 12 ], 0, 'Lore:Page' );

		$this->assertNotNull( $mapper->map( 3000, 'Lore:Page', self::NAMESPACES ) );
	}
}
