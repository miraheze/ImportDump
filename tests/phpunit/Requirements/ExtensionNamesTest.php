<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Tests\Requirements;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Context\RequestContext;
use MediaWiki\MainConfigNames;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\Requirements\ExtensionNames;
use Wikimedia\ObjectCache\WANObjectCache;
use function file_put_contents;
use function json_encode;
use function mkdir;

/**
 * @covers \Miraheze\RequestImport\Requirements\ExtensionNames
 * @group RequestImport
 * @group medium
 */
class ExtensionNamesTest extends MediaWikiIntegrationTestCase {

	private function getExtensionNames(): ExtensionNames {
		$directory = $this->getNewTempDirectory();
		$this->addExtension( $directory, 'Named', [ 'namemsg' => 'mainpage' ] );
		$this->addExtension( $directory, 'MissingMessage', [ 'namemsg' => 'requestimport-no-such-message' ] );
		$this->addExtension( $directory, 'Unnamed', [] );

		return new ExtensionNames(
			WANObjectCache::newEmpty(),
			new ServiceOptions( ExtensionNames::CONSTRUCTOR_OPTIONS, [
				MainConfigNames::ExtensionDirectory => $directory,
				MainConfigNames::StyleDirectory => $this->getNewTempDirectory(),
			] )
		);
	}

	private function addExtension( string $directory, string $name, array $info ): void {
		mkdir( "$directory/$name" );
		file_put_contents( "$directory/$name/extension.json", json_encode( [
			'name' => $name,
			'manifest_version' => 2,
		] + $info ) );
	}

	public function testUsesTheNameMessage(): void {
		$context = RequestContext::getMain();

		$this->assertSame(
			$context->msg( 'mainpage' )->text(),
			$this->getExtensionNames()->getName( $context, 'Named' )
		);
	}

	/** @dataProvider provideFallbacks */
	public function testFallsBackToTheName( string $name ): void {
		$this->assertSame(
			$name,
			$this->getExtensionNames()->getName( RequestContext::getMain(), $name )
		);
	}

	public static function provideFallbacks(): array {
		return [
			'message does not exist' => [ 'MissingMessage' ],
			'no name message' => [ 'Unnamed' ],
			'not an extension that is known' => [ 'NotThere' ],
		];
	}
}
