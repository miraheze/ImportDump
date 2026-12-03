<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteCheckResult;
use Miraheze\RequestImport\Remote\RemoteDeletedFilesResult;
use Miraheze\RequestImport\Remote\RemoteExtrasResult;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteImportReport;
use Miraheze\RequestImport\Remote\RemoteImportResult;
use Miraheze\RequestImport\Remote\RemoteReplayResult;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Remote\RemoteVerification;
use function strpos;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteImportReport
 */
class RemoteImportReportTest extends MediaWikiUnitTestCase {

	private function newRemote( RemoteImportOptions $options ): RemoteRequest {
		return new RemoteRequest( 1, 'https://example.org/w/api.php', 'Example', '', '', 10, 50, 2, $options, [] );
	}

	/**
	 * @param ?string $resumedFrom
	 * @param RemoteVerification $verification
	 * @param list<string> $notices
	 */
	private function newResult(
		?string $resumedFrom,
		RemoteVerification $verification,
		array $notices
	): RemoteImportResult {
		return new RemoteImportResult(
			1200,
			3,
			5,
			1,
			new RemoteDeletedFilesResult( 7, 2, 3 ),
			4,
			0,
			20,
			2,
			new RemoteReplayResult( 3, 2, 14, 5, 9 ),
			new RemoteExtrasResult( 2, 1, 3, 4, 6, 7 ),
			[ 'model:Scribunto' => 12, 'slot:thing' => 40 ],
			$notices,
			$verification,
			$resumedFrom
		);
	}

	/** @param list<RemoteCheckResult> $checks */
	private function newVerification( array $checks, string $error ): RemoteVerification {
		return new RemoteVerification( 94200, 94100, 12480, 12000, 3100, 3100, $checks, $error );
	}

	private function newSame(): RemoteVerification {
		return $this->newVerification( [ new RemoteCheckResult( 'Edits', 25, 0, 0, [], '' ) ], '' );
	}

	public function testReportTellsWhatWasDone(): void {
		$options = RemoteImportOptions::fromArray( [ 'deleted' => true, 'logs' => true ] );
		$report = RemoteImportReport::format(
			$this->newRemote( $options ),
			$this->newResult( null, $this->newSame(), [] )
		);

		$this->assertStringContainsString( 'This import read the wiki from the start.', $report );
		$this->assertStringNotContainsString( 'Later changes', $report );
		$this->assertStringContainsString( 'Edits: 1,200 added, 3 skipped', $report );
		$this->assertStringContainsString( 'Deleted edits: 5 archived, 1 skipped', $report );
		$this->assertStringContainsString( 'File versions: 4 uploaded, 0 skipped', $report );
		$this->assertStringContainsString(
			'Deleted file versions: 7 archived, 2 skipped, 3 without their file',
			$report
		);
		$this->assertStringContainsString( 'Log lines: 20 added, 2 skipped', $report );
		$this->assertStringNotContainsString( 'Protections', $report );
		$this->assertStringNotContainsString( 'Abuse filters', $report );
	}

	public function testExtrasAreOnlyShownWhenAskedFor(): void {
		$options = RemoteImportOptions::fromArray( [
			'abusefilters' => true,
			'interwiki' => true,
			'protections' => true,
		] );
		$report = RemoteImportReport::format(
			$this->newRemote( $options ),
			$this->newResult( null, $this->newSame(), [] )
		);

		$this->assertStringContainsString( 'Protections: 6 added, 7 skipped', $report );
		$this->assertStringContainsString( 'Interwiki: 3 added, 4 skipped', $report );
		$this->assertStringContainsString( 'Abuse filters: 2 added, all disabled, 1 skipped', $report );
	}

	public function testUpdateOfAnEarlierImportSaysHowFarThatGot(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( '20200102030405', $this->newSame(), [] )
		);

		$this->assertStringContainsString( 'That one had reached 2020-01-02 03:04:05 UTC.', $report );
		$this->assertStringContainsString(
			'Later changes: 3 pages moved, 2 pages deleted, 14 edits restored, ' .
				'9 edits merged into other pages, 5 protections put on again',
			$report
		);
	}

	public function testWhatCannotBeKeptIsListedMostFirst(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newSame(), [] )
		);

		$this->assertLessThan( strpos( $report, 'model:Scribunto (12)' ), strpos( $report, 'slot:thing (40)' ) );
	}

	public function testVerificationShowsHowCloseTheImportIs(): void {
		$checks = [
			new RemoteCheckResult( 'Edits', 25, 1, 2, [ 'Edit 10 has different text' ], '' ),
			new RemoteCheckResult( 'File versions', 9, 0, 0, [], '' ),
		];

		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newVerification( $checks, '' ), [] )
		);

		$this->assertStringContainsString( 'Edits: 94,100 of 94,200 (99.9%)', $report );
		$this->assertStringContainsString( 'Edits compared one by one: 25, 2 put back, 1 not the same', $report );
		$this->assertStringContainsString( '    Edit 10 has different text', $report );
		$this->assertStringContainsString( 'File versions compared one by one: 9', $report );
		$this->assertStringNotContainsString( 'Everything that was compared is the same.', $report );
	}

	public function testVerificationThatFoundNothingSaysSo(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newSame(), [] )
		);

		$this->assertStringContainsString( 'Everything that was compared is the same.', $report );
	}

	public function testComparisonThatCouldNotBeMadeSaysSo(): void {
		$checks = [ RemoteCheckResult::newFailed( 'Log lines', 'rate-limited' ) ];
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newVerification( $checks, '' ), [] )
		);

		$this->assertStringContainsString( 'Log lines could not be compared (rate-limited).', $report );
		$this->assertStringNotContainsString( 'Everything that was compared is the same.', $report );
	}

	public function testVerificationThatCouldNotReadTheCountsSaysSo(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newVerification( [], 'rate-limited' ), [] )
		);

		$this->assertStringContainsString( 'The counts could not be read (rate-limited).', $report );
	}

	public function testReportTellsWhatWasLeftOut(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newSame(), [ 'The deleted edits were left out.' ] )
		);

		$this->assertStringContainsString( "Left out:\n  The deleted edits were left out.", $report );
		$this->assertStringNotContainsString(
			'Left out:',
			RemoteImportReport::format(
				$this->newRemote( RemoteImportOptions::none() ),
				$this->newResult( null, $this->newSame(), [] )
			)
		);
	}
}
