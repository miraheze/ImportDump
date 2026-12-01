<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Requirements;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Requirements\TargetState;

/**
 * @covers \Miraheze\RequestImport\Requirements\TargetState
 */
class TargetStateTest extends MediaWikiUnitTestCase {

	public function testLicenseIsTheFirstAddressOfTheSetting(): void {
		$state = new TargetState( null, [ 'license' => [ ' https://example.org/license ', 'other' ] ], [] );

		$this->assertSame( 'https://example.org/license', $state->getLicense() );
	}

	/** @dataProvider provideUnknownLicenses */
	public function testLicenseIsNullWhenItIsNotKnown( array $settings ): void {
		$this->assertNull( ( new TargetState( null, $settings, [] ) )->getLicense() );
	}

	public static function provideUnknownLicenses(): array {
		return [
			'left out' => [ [] ],
			'empty list' => [ [ 'license' => [] ] ],
			'blank address' => [ [ 'license' => [ '  ' ] ] ],
			'not a list' => [ [ 'license' => true ] ],
		];
	}

	public function testEmptyStateKnowsNoLicense(): void {
		$this->assertNull( TargetState::empty()->getLicense() );
	}
}
