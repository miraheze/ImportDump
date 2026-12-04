<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Unit\Remote;

use MediaWikiUnitTestCase;
use Miraheze\RequestImport\Remote\RemoteAbuseFilter;
use Miraheze\RequestImport\Remote\RemoteAbuseFilterReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use function http_build_query;
use function iterator_to_array;
use function json_encode;

/**
 * @covers \Miraheze\RequestImport\Remote\RemoteAbuseFilter
 * @covers \Miraheze\RequestImport\Remote\RemoteAbuseFilterReader
 */
class RemoteAbuseFilterReaderTest extends MediaWikiUnitTestCase {

	private const string API = 'https://example.org/w/api.php';

	/** @param array<string, string|int> $params */
	private function getUrl( array $params ): string {
		$base = [
			'action' => 'query',
			'format' => 'json',
			'formatversion' => 2,
			'list' => 'abusefilters',
			'abflimit' => 100,
			'abfprop' => 'id|description|pattern|actions|comments|status|private',
		];

		return self::API . '?' . http_build_query( $base + $params );
	}

	public function testFilterIsRead(): void {
		$filter = RemoteAbuseFilter::newFromApi( [
			'id' => 3,
			'description' => 'Test filter',
			'pattern' => 'added_lines contains "x"',
			'actions' => 'warn,disallow',
			'comments' => 'Notes',
			'private' => true,
			'deleted' => false,
		] );

		$this->assertNotNull( $filter );
		$this->assertSame( 3, $filter->id );
		$this->assertSame( [ 'warn', 'disallow' ], $filter->actions );
		$this->assertTrue( $filter->private );
		$this->assertFalse( $filter->deleted );
	}

	public function testFilterWithoutRulesIsLeftOut(): void {
		$filter = RemoteAbuseFilter::newFromApi( [ 'id' => 4, 'description' => 'Hidden', 'private' => true ] );

		$this->assertNull( $filter );
	}

	public function testFilterWithNoActionsHasNone(): void {
		$filter = RemoteAbuseFilter::newFromApi( [ 'id' => 5, 'pattern' => 'true', 'actions' => '' ] );

		$this->assertNotNull( $filter );
		$this->assertSame( [], $filter->actions );
	}

	public function testFiltersAreReadUntilNothingContinues(): void {
		$fetcher = new FakeRemoteFetcher( [
			$this->getUrl( [ 'abfstartid' => 3 ] ) => json_encode( [
				'query' => [ 'abusefilters' => [ [ 'id' => 3, 'pattern' => 'true' ] ] ],
			] ),
			$this->getUrl( [] ) => json_encode( [
				'continue' => [ 'abfstartid' => 3 ],
				'query' => [ 'abusefilters' => [ [ 'id' => 1, 'pattern' => 'true' ], [ 'id' => 2 ] ] ],
			] ),
		] );

		$reader = new RemoteAbuseFilterReader( new RemoteWikiClient( $fetcher ) );
		$batches = iterator_to_array( $reader->read( $fetcher, self::API ), false );

		$this->assertCount( 2, $batches );
		$this->assertSame( 1, $batches[0]['skipped'] );
		$this->assertSame( 3, $batches[1]['filters'][0]->id );
	}
}
