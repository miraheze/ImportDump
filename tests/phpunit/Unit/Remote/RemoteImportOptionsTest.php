<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use function array_fill_keys;
use function array_keys;
use function array_merge;
use function sort;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteImportOptions
 */
class RemoteImportOptionsTest extends MediaWikiUnitTestCase {

	public function testNoneHasNothingOn(): void {
		$options = RemoteImportOptions::none();

		$this->assertSame( [], $options->getEnabled() );
		$names = array_merge(
			RemoteImportOptions::NAMES,
			RemoteImportOptions::LIST_NAMES,
			RemoteImportOptions::ADDRESS_NAMES
		);
		$this->assertSame( $names, array_keys( $options->toArray() ) );
	}

	public function testNamesAreInOrder(): void {
		$names = RemoteImportOptions::NAMES;
		sort( $names );

		$this->assertSame( RemoteImportOptions::NAMES, $names );
	}

	public function testFromArrayReadsEachOption(): void {
		$options = RemoteImportOptions::fromArray( [
			'abusefilters' => true,
			'clearwiki' => true,
			'logs' => 1,
			'preserveids' => true,
			'unknown' => true,
		] );

		$this->assertTrue( $options->abuseFilters );
		$this->assertFalse( $options->deleted );
		$this->assertFalse( $options->interwiki );
		$this->assertTrue( $options->logs );
		$this->assertTrue( $options->preserveIds );
		$this->assertFalse( $options->protections );
		$this->assertSame( [ 'abusefilters', 'clearwiki', 'logs', 'preserveids' ], $options->getEnabled() );
	}

	public function testJsonKeepsEveryOption(): void {
		$options = RemoteImportOptions::fromArray( [ 'deleted' => true, 'protections' => true ] );

		$this->assertEquals( $options, RemoteImportOptions::fromJson( $options->toJson() ) );
	}

	/** @dataProvider provideBrokenJson */
	public function testJsonThatIsNotAnObjectGivesNone( string $json ): void {
		$this->assertEquals( RemoteImportOptions::none(), RemoteImportOptions::fromJson( $json ) );
	}

	public static function provideBrokenJson(): array {
		return [
			'empty' => [ '' ],
			'not json' => [ 'logs' ],
			'a number' => [ '3' ],
			'null' => [ 'null' ],
		];
	}

	public function testLimitKeepsOnlyWhatIsAllowed(): void {
		$requested = RemoteImportOptions::fromArray( [
			'abusefilters' => true,
			'deleted' => true,
			'logs' => true,
		] );

		$limited = $requested->limitTo( [ 'deleted' => true, 'logs' => false, 'protections' => true ] );

		$this->assertSame( [ 'deleted' ], $limited->getEnabled() );
	}

	public function testLimitToNothingTurnsEverythingOff(): void {
		$requested = RemoteImportOptions::fromArray( array_fill_keys( RemoteImportOptions::NAMES, true ) );

		$this->assertSame( [], $requested->limitTo( [] )->getEnabled() );
	}

	public function testListsAreReadFromTextAndFromLists(): void {
		$fromText = RemoteImportOptions::fromArray( [
			'namespaces' => '0|1, 10 x 4|0',
			'logtypes' => 'move|Delete block',
		] );
		$fromLists = RemoteImportOptions::fromArray( [
			'namespaces' => [ 0, '1', 'a', 10 ],
			'logtypes' => [ 'move', 5 ],
		] );

		$this->assertSame( [ 0, 1, 10, 4 ], $fromText->namespaces );
		$this->assertSame( [ 'move', 'block' ], $fromText->logTypes );
		$this->assertSame( [ 0, 1, 10 ], $fromLists->namespaces );
		$this->assertSame( [ 'move' ], $fromLists->logTypes );
		$this->assertEquals( $fromText, RemoteImportOptions::fromJson( $fromText->toJson() ) );
	}

	public function testListsAreOnlyKeptWhenAllowed(): void {
		$requested = RemoteImportOptions::fromArray( [ 'namespaces' => '0|1', 'logtypes' => 'move' ] );

		$this->assertSame( [], $requested->limitTo( [ 'logtypes' => true ] )->namespaces );
		$this->assertSame( [ 'move' ], $requested->limitTo( [ 'logtypes' => true ] )->logTypes );
		$this->assertSame( [ 0, 1 ], $requested->limitTo( [ 'namespaces' => true ] )->namespaces );
	}

	public function testListsAreNotListedAsEnabled(): void {
		$options = RemoteImportOptions::fromArray( [ 'namespaces' => '0', 'skipcomments' => true ] );

		$this->assertSame( [ 'skipcomments' ], $options->getEnabled() );
	}

	public function testPageIdsAreReadFromTextAndFromLists(): void {
		$fromText = RemoteImportOptions::fromArray( [ 'pageids' => "12\n7|12, 0 x 30\n-4" ] );
		$fromList = RemoteImportOptions::fromArray( [ 'pageids' => [ 5, '6', 'a', 0, -2 ] ] );

		$this->assertSame( [ 12, 7, 30 ], $fromText->pageIds );
		$this->assertSame( [ 5, 6 ], $fromList->pageIds );
		$this->assertEquals( $fromText, RemoteImportOptions::fromJson( $fromText->toJson() ) );
		$this->assertSame( [], RemoteImportOptions::none()->pageIds );
	}

	public function testPageIdsAreOnlyKeptWhenAllowed(): void {
		$requested = RemoteImportOptions::fromArray( [ 'pageids' => '1|2' ] );

		$this->assertSame( [], $requested->limitTo( [] )->pageIds );
		$this->assertSame( [ 1, 2 ], $requested->limitTo( [ 'pageids' => true ] )->pageIds );
		$this->assertSame( [], $requested->getEnabled() );
	}

	public function testImagesUrlIsOnlyKeptForAnAddressOfTheWeb(): void {
		$kept = RemoteImportOptions::fromArray( [ 'imagesurl' => ' https://images.example.org/w/images ' ] );
		$this->assertSame( 'https://images.example.org/w/images', $kept->imagesUrl );

		$invalid = [ 'ftp://example.org/images', 'https://', 'https://a.org/with space', [ 'https://a.org' ] ];
		foreach ( $invalid as $value ) {
			$this->assertSame( '', RemoteImportOptions::fromArray( [ 'imagesurl' => $value ] )->imagesUrl );
		}

		$this->assertSame( '', RemoteImportOptions::none()->imagesUrl );
	}

	public function testImagesUrlIsOnlyKeptWhenAllowed(): void {
		$requested = RemoteImportOptions::fromArray( [ 'imagesurl' => 'https://images.example.org' ] );

		$this->assertSame( '', $requested->limitTo( [] )->imagesUrl );
		$this->assertSame( 'https://images.example.org', $requested->limitTo( [ 'imagesurl' => true ] )->imagesUrl );
		$this->assertSame( [], $requested->getEnabled() );
		$this->assertEquals( $requested, RemoteImportOptions::fromJson( $requested->toJson() ) );
	}

	public function testAccountsAndBlocksAreOptionsOfTheirOwn(): void {
		$options = RemoteImportOptions::fromArray( [ 'blocks' => true, 'stubusers' => true ] );

		$this->assertTrue( $options->blocks );
		$this->assertTrue( $options->stubUsers );
		$this->assertSame( [ 'blocks', 'stubusers' ], $options->getEnabled() );
		$this->assertSame( [ 'stubusers' ], $options->limitTo( [ 'stubusers' => true ] )->getEnabled() );
	}
}
