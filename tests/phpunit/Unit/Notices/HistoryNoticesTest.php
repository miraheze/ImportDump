<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Notices;

use MediaWiki\Context\IContextSource;
use MediaWiki\Message\Message;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Notices\HistoryNotices;
use Miraheze\RequestImport\Notices\NoticeAudience;
use Miraheze\RequestImport\Notices\NoticeSeverity;
use Miraheze\RequestImport\Request\RequestHistory;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;

/**
 * @covers \Miraheze\RequestImport\Notices\HistoryNotices
 */
class HistoryNoticesTest extends MediaWikiUnitTestCase {

	private function getNotices( ?RequestHistory $history ): array {
		$message = $this->createMock( Message::class );
		$message->method( 'escaped' )->willReturn( 'history' );

		$context = $this->createMock( IContextSource::class );
		$context->method( 'msg' )->willReturn( $message );

		$requestManager = $this->createMock( RequestManager::class );
		$requestManager->method( 'getHistory' )->willReturn( $history );

		return new HistoryNotices()->getNotices( $requestManager, $context, RequestStatus::Pending );
	}

	/** @dataProvider provideHistoryWithoutMissingRevisions */
	public function testShowsANoticeWhenNoRevisionsAreMissing( RequestHistory $history ): void {
		$notices = $this->getNotices( $history );

		$this->assertCount( 1, $notices );
		$this->assertSame( NoticeSeverity::Notice, $notices[0]->severity );
		$this->assertFalse( $notices[0]->invalidates );
	}

	public static function provideHistoryWithoutMissingRevisions(): array {
		return [
			'full' => [ RequestHistory::Full ],
			'unknown' => [ RequestHistory::Unknown ],
		];
	}

	public function testShowsNothingForMissingRevisionsOrWithoutACheck(): void {
		$this->assertSame( [], $this->getNotices( RequestHistory::Partial ) );
		$this->assertSame( [], $this->getNotices( null ) );
	}

	public function testIsForHandlersOnly(): void {
		$this->assertSame( NoticeAudience::Handlers, new HistoryNotices()->getAudience() );
	}
}
