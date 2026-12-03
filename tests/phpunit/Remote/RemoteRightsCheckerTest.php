<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Remote;

use MediaWiki\MainConfigNames;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Remote\PreflightProblemKind;
use Miraheze\RequestImport\Remote\RemoteFetcher;
use Miraheze\RequestImport\Remote\RemotePageRights;
use Miraheze\RequestImport\Remote\RemoteRightsChecker;
use Miraheze\RequestImport\Remote\RemoteTitleMapper;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use Miraheze\RequestImport\Remote\RemoteWikiInfo;
use function array_filter;
use function array_keys;
use function array_values;
use const NS_HELP;
use const NS_MEDIAWIKI;
use const NS_USER;

/**
 * @group RequestImport
 * @covers \Miraheze\RequestImport\Remote\RemoteRightsChecker
 */
class RemoteRightsCheckerTest extends MediaWikiIntegrationTestCase {

	private const string API = 'https://example.org/w/api.php';

	/**
	 * @param callable $answer Gets the parameters of a query and gives what the wiki answers to it.
	 * @param list<array<string, mixed>> &$asked Gets the parameters of each query that was made.
	 */
	private function newChecker( callable $answer, array &$asked ): RemoteRightsChecker {
		$client = $this->createMock( RemoteWikiClient::class );
		$client->method( 'openReader' )->willReturn( $this->createNoopMock( RemoteFetcher::class ) );
		$client->method( 'query' )->willReturnCallback(
			// @phan-suppress-next-line PhanUnusedClosureParameter
			static function ( RemoteFetcher $fetcher, string $url, array $params ) use ( $answer, &$asked ): array {
				$asked[] = $params;
				return $answer( $params );
			}
		);

		$services = $this->getServiceContainer();
		$pageRights = $services->getService( 'RequestImport.RemotePageRights' );
		'@phan-var RemotePageRights $pageRights';

		return new RemoteRightsChecker(
			$client,
			$pageRights,
			new RemoteTitleMapper( $services->getNamespaceInfo(), $services->getTitleFactory() )
		);
	}

	private function newInfo(): RemoteWikiInfo {
		return new RemoteWikiInfo(
			self::API, 'Example', 'MediaWiki 1.43.0', 'en', '', '', 5, 5, 0,
			[
				NS_MEDIAWIKI => [ 'name' => 'MediaWiki', 'canonical' => 'MediaWiki', 'content' => false ],
				NS_USER => [ 'name' => 'User', 'canonical' => 'User', 'content' => false ],
				NS_HELP => [ 'name' => 'Help', 'canonical' => 'Help', 'content' => false ],
			],
			[]
		);
	}

	/**
	 * @param array<int, list<string>> $titles The titles that the wiki has, by namespace.
	 * @return array<string, mixed>
	 */
	private function answerWith( array $titles, array $params ): array {
		$namespace = (int)$params['apnamespace'];
		$pages = [];
		foreach ( $titles[$namespace] ?? [] as $title ) {
			$pages[] = [ 'pageid' => 1, 'ns' => $namespace, 'title' => $title ];
		}

		return [ 'query' => [ 'allpages' => $pages ] ];
	}

	public function testPagesOfTheInterfaceAndOfScriptsAreFound(): void {
		$asked = [];
		$titles = [
			NS_MEDIAWIKI => [ 'MediaWiki:Sidebar', 'MediaWiki:Common.js' ],
			NS_USER => [ 'User:Example/common.js', 'User:Example/notes' ],
		];

		$found = $this->newChecker(
			fn ( array $params ): array => $this->answerWith( $titles, $params ),
			$asked
		)->find( $this->newInfo(), null );

		$this->assertSame( [ 'editinterface', 'editsitejs', 'edituserjs' ], array_keys( $found ) );
		$this->assertSame( [ 'MediaWiki:Sidebar', 'MediaWiki:Common.js' ], $found['editinterface'] );
		$this->assertSame( [ 'MediaWiki:Common.js' ], $found['editsitejs'] );
		$this->assertSame( [ 'User:Example/common.js' ], $found['edituserjs'] );
	}

	public function testWikiWithoutSuchPagesNeedsNoRights(): void {
		$asked = [];
		$found = $this->newChecker(
			fn ( array $params ): array => $this->answerWith( [ NS_USER => [ 'User:Example/notes' ] ], $params ),
			$asked
		)->find( $this->newInfo(), null );

		$this->assertSame( [], $found );
	}

	public function testOnlyAFewExamplesAreKept(): void {
		$asked = [];
		$names = [];
		for ( $i = 1; $i <= 8; $i++ ) {
			$names[] = "MediaWiki:Page$i";
		}

		$found = $this->newChecker(
			fn ( array $params ): array => $this->answerWith( [ NS_MEDIAWIKI => $names ], $params ),
			$asked
		)->find( $this->newInfo(), null );

		$this->assertCount( 5, $found['editinterface'] );
	}

	public function testPagesAreReadUntilThereAreNoMore(): void {
		$asked = [];
		$found = $this->newChecker(
			static function ( array $params ): array {
				if ( (int)$params['apnamespace'] !== NS_MEDIAWIKI ) {
					return [ 'query' => [ 'allpages' => [] ] ];
				}

				$continued = isset( $params['apcontinue'] );
				return [
					'query' => [ 'allpages' => [ [
						'pageid' => 1,
						'ns' => NS_MEDIAWIKI,
						'title' => $continued ? 'MediaWiki:Common.js' : 'MediaWiki:Sidebar',
					] ] ],
				] + ( $continued ? [] : [ 'continue' => [ 'apcontinue' => 'Sidebar' ] ] );
			},
			$asked
		)->find( $this->newInfo(), null );

		$this->assertSame( [ 'editinterface', 'editsitejs' ], array_keys( $found ) );
	}

	public function testNamespaceThatIsProtectedNeedsItsRightWithOnePage(): void {
		$this->overrideConfigValue( MainConfigNames::NamespaceProtection, [ NS_HELP => [ 'gadgets-edit' ] ] );

		$asked = [];
		$found = $this->newChecker(
			fn ( array $params ): array => $this->answerWith( [ NS_HELP => [ 'Help:Page' ] ], $params ),
			$asked
		)->find( $this->newInfo(), null );

		$this->assertSame( [ 'gadgets-edit' => [ 'Help:Page' ] ], $found );
		$help = array_values( array_filter(
			$asked,
			static fn ( array $params ): bool => (int)$params['apnamespace'] === NS_HELP
		) );
		$this->assertCount( 1, $help );
		$this->assertSame( 1, $help[0]['aplimit'] );
	}

	public function testWikiThatCannotBeReadIsNotAProblem(): void {
		$asked = [];
		$found = $this->newChecker(
			static function (): never {
				throw new RemoteWikiException( PreflightProblemKind::RateLimited, 'Slow down' );
			},
			$asked
		)->find( $this->newInfo(), null );

		$this->assertSame( [], $found );
	}
}
