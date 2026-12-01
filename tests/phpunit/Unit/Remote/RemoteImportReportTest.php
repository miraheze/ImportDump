<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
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
		return new RemoteRequest( 1, 'https://example.org/w/api.php', 'Example', '', '', 10, 50, 2, $options );
	}

	private function newResult( ?string $resumedFrom, RemoteVerification $verification ): RemoteImportResult {
		return new RemoteImportResult(
			1200,
			3,
			5,
			1,
			4,
			0,
			20,
			2,
			new RemoteReplayResult( 3, 2, 14, 5 ),
			new RemoteExtrasResult( 2, 1, 3, 4, 6, 7 ),
			[ 'model:Scribunto' => 12, 'slot:thing' => 40 ],
			$verification,
			$resumedFrom
		);
	}

	private function newVerification( int $sampled, int $matched, string $error ): RemoteVerification {
		return new RemoteVerification( 94200, 94100, 12480, 12000, 3100, 3100, $sampled, $matched, [], $error );
	}

	public function testReportTellsWhatWasDone(): void {
		$options = RemoteImportOptions::fromArray( [ 'deleted' => true, 'logs' => true ] );
		$report = RemoteImportReport::format(
			$this->newRemote( $options ),
			$this->newResult( null, $this->newVerification( 25, 25, '' ) )
		);

		$this->assertStringContainsString( 'This import read the wiki from the start.', $report );
		$this->assertStringNotContainsString( 'Later changes', $report );
		$this->assertStringContainsString( 'Edits: 1,200 added, 3 skipped', $report );
		$this->assertStringContainsString( 'Deleted edits: 5 archived, 1 skipped', $report );
		$this->assertStringContainsString( 'File versions: 4 uploaded, 0 skipped', $report );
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
			$this->newResult( null, $this->newVerification( 25, 25, '' ) )
		);

		$this->assertStringContainsString( 'Protections: 6 added, 7 skipped', $report );
		$this->assertStringContainsString( 'Interwiki: 3 added, 4 skipped', $report );
		$this->assertStringContainsString( 'Abuse filters: 2 added, all disabled, 1 skipped', $report );
	}

	public function testUpdateOfAnEarlierImportSaysHowFarThatGot(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( '20200102030405', $this->newVerification( 25, 25, '' ) )
		);

		$this->assertStringContainsString( 'That one had reached 2020-01-02 03:04:05 UTC.', $report );
		$this->assertStringContainsString(
			'Later changes: 3 pages moved, 2 pages deleted, 14 edits restored, 5 protections put on again',
			$report
		);
	}

	public function testWhatCannotBeKeptIsListedMostFirst(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newVerification( 25, 25, '' ) )
		);

		$this->assertLessThan( strpos( $report, 'model:Scribunto (12)' ), strpos( $report, 'slot:thing (40)' ) );
	}

	public function testVerificationShowsHowCloseTheImportIs(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newVerification( 25, 24, '' ) )
		);

		$this->assertStringContainsString( 'Edits: 94,100 of 94,200 (99.9%)', $report );
		$this->assertStringContainsString( 'Edits compared one by one: 24 of 25 (96.0%)', $report );
		$this->assertStringNotContainsString( 'Everything that was compared is the same.', $report );
	}

	public function testVerificationThatCouldNotBeFinishedSaysSo(): void {
		$report = RemoteImportReport::format(
			$this->newRemote( RemoteImportOptions::none() ),
			$this->newResult( null, $this->newVerification( 0, 0, 'rate-limited' ) )
		);

		$this->assertStringContainsString( 'The check could not be finished (rate-limited).', $report );
	}
}
