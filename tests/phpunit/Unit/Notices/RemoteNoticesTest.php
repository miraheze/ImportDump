<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Notices;

use MediaWiki\Context\IContextSource;
use MediaWiki\Message\Message;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Notices\NoticeAudience;
use Miraheze\RequestImport\Notices\NoticeSeverity;
use Miraheze\RequestImport\Notices\RemoteNotices;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;

/**
 * @covers \Miraheze\RequestImport\Notices\RemoteNotices
 */
class RemoteNoticesTest extends MediaWikiUnitTestCase {

	private function getNotices( RequestType $type ): array {
		$message = $this->createMock( Message::class );
		$message->method( 'escaped' )->willReturn( 'not ready' );

		$context = $this->createMock( IContextSource::class );
		// @phan-suppress-next-line PhanTypeMismatchArgumentProbablyReal
		$context->method( 'msg' )->with( 'requestimport-info-remote-not-ready' )->willReturn( $message );

		$requestManager = $this->createMock( RequestManager::class );
		$requestManager->method( 'getType' )->willReturn( $type );

		return new RemoteNotices()->getNotices( $requestManager, $context, RequestStatus::Pending );
	}

	public function testRequestThatImportsFromAnAddressCannotBeStarted(): void {
		$notices = $this->getNotices( RequestType::Remote );

		$this->assertCount( 1, $notices );
		$this->assertSame( NoticeSeverity::Warning, $notices[0]->severity );
		$this->assertSame( 'not ready', $notices[0]->html );
		$this->assertTrue( $notices[0]->invalidates );
		$this->assertFalse( $notices[0]->declines );
	}

	/** @dataProvider provideOtherTypes */
	public function testOtherRequestsAreLeftAlone( RequestType $type ): void {
		$this->assertSame( [], $this->getNotices( $type ) );
	}

	public static function provideOtherTypes(): array {
		return [
			'images' => [ RequestType::Images ],
			'xml' => [ RequestType::Xml ],
		];
	}

	public function testIsForHandlers(): void {
		$provider = new RemoteNotices();

		$this->assertSame( NoticeAudience::Handlers, $provider->getAudience() );
		$this->assertFalse( $provider->isAlwaysAtTop() );
		$this->assertFalse( $provider->requiresTargetAccess() );
	}
}
