<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Request;

use Generator;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Request\RequestHistory;
use Miraheze\RequestImport\Request\RequestStage;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;
use function array_column;
use function array_slice;

/**
 * @covers \Miraheze\RequestImport\Request\RequestHistory
 * @covers \Miraheze\RequestImport\Request\RequestStage
 * @covers \Miraheze\RequestImport\Request\RequestStatus
 * @covers \Miraheze\RequestImport\Request\RequestType
 */
class RequestEnumsTest extends MediaWikiUnitTestCase {

	public function testStatusesKeepTheirStoredValues(): void {
		$this->assertSame(
			[ 'complete', 'declined', 'failed', 'inprogress', 'partial', 'pending', 'starting', 'verifying' ],
			array_column( RequestStatus::cases(), 'value' )
		);
	}

	public function testStatusLabelKey(): void {
		$this->assertSame( 'requestimport-label-inprogress', RequestStatus::InProgress->getLabelKey() );
	}

	/** @dataProvider provideRunning */
	public function testIsRunning( RequestStatus $status, bool $expected ): void {
		$this->assertSame( $expected, $status->isRunning() );
	}

	public static function provideRunning(): Generator {
		yield 'starting' => [ RequestStatus::Starting, true ];
		yield 'inprogress' => [ RequestStatus::InProgress, true ];
		yield 'pending' => [ RequestStatus::Pending, false ];
		yield 'partial' => [ RequestStatus::Partial, false ];
		yield 'complete' => [ RequestStatus::Complete, false ];
	}

	public function testStagesRunInOrder(): void {
		$this->assertSame(
			[
				'download', 'namespaces', 'import', 'deletedpages', 'logs', 'extras', 'files', 'deletedfiles',
				'users', 'sitestats', 'textindex', 'recentchanges', 'refreshlinks', 'counts', 'images',
			],
			array_column( RequestStage::cases(), 'value' )
		);

		$this->assertSame( 0, RequestStage::Download->getPosition() );
		$this->assertSame( 13, RequestStage::Counts->getPosition() );
	}

	/** @dataProvider provideHasImported */
	public function testStageHasImported( RequestStage $stage, bool $expected ): void {
		$this->assertSame( $expected, $stage->hasImported() );
	}

	public static function provideHasImported(): Generator {
		yield 'download' => [ RequestStage::Download, false ];
		yield 'namespaces' => [ RequestStage::Namespaces, false ];
		yield 'import' => [ RequestStage::Import, false ];
		yield 'deletedpages' => [ RequestStage::DeletedPages, false ];
		yield 'logs' => [ RequestStage::Logs, false ];
		yield 'extras' => [ RequestStage::Extras, false ];
		yield 'files' => [ RequestStage::Files, false ];
		yield 'deletedfiles' => [ RequestStage::DeletedFiles, false ];
		yield 'users' => [ RequestStage::Users, false ];
		yield 'sitestats' => [ RequestStage::SiteStats, true ];
		yield 'counts' => [ RequestStage::Counts, true ];
		yield 'images' => [ RequestStage::Images, false ];
	}

	public function testStagesOfEachType(): void {
		$this->assertSame( [ RequestStage::Images ], RequestStage::forType( RequestType::Images ) );

		$xml = RequestStage::forType( RequestType::Xml );
		$this->assertCount( 7, $xml );
		$this->assertSame( RequestStage::Download, $xml[0] );
		$this->assertNotContains( RequestStage::Images, $xml );

		$this->assertNotContains( RequestStage::Namespaces, $xml );
		$this->assertNotContains( RequestStage::Files, $xml );

		$remote = RequestStage::forType( RequestType::Remote );
		$this->assertCount( 13, $remote );
		$this->assertNotContains( RequestStage::Download, $remote );
		$this->assertSame( [ RequestStage::Namespaces, RequestStage::Import ], array_slice( $remote, 0, 2 ) );
		$this->assertNotContains( RequestStage::Users, $xml );
		$this->assertContains( RequestStage::Files, $remote );
		$this->assertSame( RequestStage::SiteStats, $remote[8] );
		$this->assertSame( RequestStage::Users, $remote[7] );
		$this->assertSame( RequestStage::DeletedFiles, $remote[6] );
		$this->assertNotContains( RequestStage::Logs, $xml );
	}

	public function testTypesKeepTheirStoredValues(): void {
		$this->assertSame( [ 'images', 'remote', 'xml' ], array_column( RequestType::cases(), 'value' ) );
	}

	public function testStageLabelKey(): void {
		$this->assertSame( 'requestimport-stage-textindex', RequestStage::TextIndex->getLabelKey() );
	}

	public function testHistoryInfoKey(): void {
		$this->assertSame( 'requestimport-info-history-partial', RequestHistory::Partial->getInfoKey() );
		$this->assertSame( [ 'full', 'partial', 'unknown' ], array_column( RequestHistory::cases(), 'value' ) );
	}
}
