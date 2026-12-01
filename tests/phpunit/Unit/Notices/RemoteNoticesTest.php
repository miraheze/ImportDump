<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Notices;

use MediaWiki\Context\IContextSource;
use MediaWiki\Language\Language;
use MediaWiki\Message\Message;
use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Notices\NoticeAudience;
use Miraheze\RequestImport\Notices\NoticeSeverity;
use Miraheze\RequestImport\Notices\RemoteNotices;
use Miraheze\RequestImport\Remote\RemoteImportOptions;
use Miraheze\RequestImport\Remote\RemoteRequest;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use function implode;

/**
 * @covers \Miraheze\RequestImport\Notices\RemoteNotices
 */
class RemoteNoticesTest extends MediaWikiUnitTestCase {

	private function newRemote( int $files, RemoteImportOptions $options ): RemoteRequest {
		return new RemoteRequest( 1, 'https://example.org/w/api.php', 'Example', '', '', 10, 50, $files, $options );
	}

	private function getNotices( ?RemoteRequest $remote ): array {
		$message = $this->createMock( Message::class );
		$message->method( 'text' )->willReturn( 'label' );
		$message->method( 'plaintextParams' )->willReturnSelf();
		$message->method( 'numParams' )->willReturnSelf();
		$message->method( 'escaped' )->willReturn( 'shown' );

		$language = $this->createMock( Language::class );
		$language->method( 'commaList' )->willReturnCallback(
			static fn ( array $list ): string => implode( ', ', $list )
		);

		$context = $this->createMock( IContextSource::class );
		$context->method( 'msg' )->willReturn( $message );
		$context->method( 'getLanguage' )->willReturn( $language );

		$requestManager = $this->createMock( RequestManager::class );
		$requestManager->method( 'getRemoteRequest' )->willReturn( $remote );

		return new RemoteNotices()->getNotices( $requestManager, $context, RequestStatus::Pending );
	}

	public function testWikiWithOnlyPagesCanBeStarted(): void {
		$this->assertSame( [], $this->getNotices( $this->newRemote( 0, RemoteImportOptions::none() ) ) );
	}

	public function testLogsAndPreservingIdsCanBeStarted(): void {
		$options = RemoteImportOptions::fromArray( [ 'logs' => true, 'preserveids' => true ] );

		$this->assertSame( [], $this->getNotices( $this->newRemote( 0, $options ) ) );
	}

	public function testContentThatCannotBeImportedYetStopsTheRequest(): void {
		$options = RemoteImportOptions::fromArray( [ 'deleted' => true, 'preserveids' => true ] );
		$notices = $this->getNotices( $this->newRemote( 0, $options ) );

		$this->assertCount( 1, $notices );
		$this->assertSame( NoticeSeverity::Warning, $notices[0]->severity );
		$this->assertSame( 'shown', $notices[0]->html );
		$this->assertTrue( $notices[0]->invalidates );
		$this->assertFalse( $notices[0]->declines );
	}

	public function testFilesAreSaidToBeLeftOutWithoutStoppingTheRequest(): void {
		$notices = $this->getNotices( $this->newRemote( 4, RemoteImportOptions::none() ) );

		$this->assertCount( 1, $notices );
		$this->assertSame( NoticeSeverity::Notice, $notices[0]->severity );
		$this->assertFalse( $notices[0]->invalidates );
	}

	public function testRequestsThatAreNotRemoteAreLeftAlone(): void {
		$this->assertSame( [], $this->getNotices( null ) );
	}

	public function testIsForHandlers(): void {
		$provider = new RemoteNotices();

		$this->assertSame( NoticeAudience::Handlers, $provider->getAudience() );
		$this->assertFalse( $provider->isAlwaysAtTop() );
		$this->assertFalse( $provider->requiresTargetAccess() );
	}
}
