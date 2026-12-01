<?php

declare( strict_types = 1 );

// @phan-file-suppress PhanUndeclaredMethod, PhanPluginUnknownObjectMethodCall

namespace Miraheze\RequestImport\Tests;

use MediaWiki\Config\HashConfig;
use MediaWiki\Config\ServiceOptions;
use MediaWikiIntegrationTestCase;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Storage\RequestStorage;
use Wikimedia\FileBackend\FileBackend;

/**
 * For the tests of the classes that store the files of the requests, which are kept in a temporary directory.
 *
 * @require-extends MediaWikiIntegrationTestCase
 */
trait UsesTempFileBackendTrait {

	private function useTempFileBackend(): void {
		$this->setService( 'RequestImport.Storage', new RequestStorage(
			$this->getServiceContainer()->getFileBackendGroup(),
			new ServiceOptions(
				RequestStorage::CONSTRUCTOR_OPTIONS,
				new HashConfig( [
					ConfigNames::Directory => $this->getNewTempDirectory(),
					ConfigNames::FileBackend => '',
				] )
			)
		) );
	}

	private function getFileBackend(): FileBackend {
		$storage = $this->getServiceContainer()->get( 'RequestImport.Storage' );
		'@phan-var RequestStorage $storage';
		return $storage->getBackend();
	}
}
