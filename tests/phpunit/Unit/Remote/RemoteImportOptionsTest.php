<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use function array_fill_keys;
use function array_keys;
use function sort;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteImportOptions
 */
class RemoteImportOptionsTest extends MediaWikiUnitTestCase {

	public function testNoneHasNothingOn(): void {
		$options = RemoteImportOptions::none();

		$this->assertSame( [], $options->getEnabled() );
		$this->assertSame( RemoteImportOptions::NAMES, array_keys( $options->toArray() ) );
	}

	public function testNamesAreInOrder(): void {
		$names = RemoteImportOptions::NAMES;
		sort( $names );

		$this->assertSame( RemoteImportOptions::NAMES, $names );
	}

	public function testFromArrayReadsEachOption(): void {
		$options = RemoteImportOptions::fromArray( [
			'abusefilters' => true,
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
		$this->assertSame( [ 'abusefilters', 'logs', 'preserveids' ], $options->getEnabled() );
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
}
