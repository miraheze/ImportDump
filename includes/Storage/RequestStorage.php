<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Storage;

use MediaWiki\Config\ConfigException;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\FileBackend\FileBackendGroup;
use MediaWiki\Status\Status;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\RequestImport\ConfigNames;
use Wikimedia\FileBackend\FileBackend;
use Wikimedia\FileBackend\FSFileBackend;
use Wikimedia\LockManager\NullLockManager;

/**
 * Where the uploaded files of the requests are kept, in the file backend that is configured for it.
 * Nothing in it is ever served to the web, so access is turned off wherever the backend can do that.
 */
class RequestStorage {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::Directory,
		ConfigNames::FileBackend,
	];

	private const string CONTAINER = 'requestimport';

	private const string UNVERIFIED_DIRECTORY = 'unverified';

	private const string ARCHIVE_DIRECTORY = 'archive';

	private ?FileBackend $backend = null;

	private bool $secured = false;

	public function __construct(
		private readonly FileBackendGroup $fileBackendGroup,
		private readonly ServiceOptions $options,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/** @throws ConfigException If neither a backend nor a directory is set. */
	public function getBackend(): FileBackend {
		$this->backend ??= $this->newBackend();
		return $this->backend;
	}

	public function getRoot(): string {
		return $this->getBackend()->getContainerStoragePath( self::CONTAINER );
	}

	public function getPath( string $name ): string {
		return $this->getRoot() . '/' . $name;
	}

	public function getUnverifiedPath( string $name ): string {
		return $this->getPath( self::UNVERIFIED_DIRECTORY . '/' . $name );
	}

	public function getArchivePath( string $name ): string {
		return $this->getPath( self::ARCHIVE_DIRECTORY . '/' . $name );
	}

	/**
	 * Makes a directory. The container is made private by the first one, so that nothing is stored before that.
	 * No index file is added to hide the listing, because it would be read as one of the stored files.
	 */
	public function prepare( string $directory ): Status {
		$backend = $this->getBackend();
		$status = Status::wrap( $backend->prepare( [ 'dir' => $directory ] ) );
		if ( !$status->isOK() || $this->secured ) {
			return $status;
		}

		$status->merge( Status::wrap( $backend->secure( [ 'dir' => $this->getRoot(), 'noAccess' => true ] ) ) );
		$this->secured = $status->isOK();

		return $status;
	}

	/**
	 * Stores a file from the disk. A file that was already stored at the destination is copied to the
	 * archive first, so that it is not lost.
	 */
	public function publishLocalFile( string $source, string $destination, string $archive ): Status {
		return $this->publish( [ 'op' => 'store', 'src' => $source ], $destination, $archive );
	}

	/** Moves a file of this backend to the destination, which is archived first like in publishLocalFile(). */
	public function publishStoredFile( string $source, string $destination, string $archive ): Status {
		return $this->publish( [ 'op' => 'move', 'src' => $source ], $destination, $archive );
	}

	/** @param array{op: string, src: string} $operation */
	private function publish( array $operation, string $destination, string $archive ): Status {
		foreach ( [ $destination, $archive ] as $path ) {
			$status = $this->prepare( FileBackend::parentStoragePath( $path ) );
			if ( !$status->isOK() ) {
				return $status;
			}
		}

		return Status::wrap( $this->getBackend()->doOperations( [
			[ 'op' => 'copy', 'src' => $destination, 'dst' => $archive, 'ignoreMissingSource' => true ],
			$operation + [ 'dst' => $destination, 'overwrite' => true ],
		] ) );
	}

	private function newBackend(): FileBackend {
		$name = (string)$this->options->get( ConfigNames::FileBackend );
		if ( $name !== '' ) {
			return $this->fileBackendGroup->get( $name );
		}

		// Files are never kept in a default place, because the upload directory can be reached from the web.
		$directory = (string)$this->options->get( ConfigNames::Directory );
		if ( $directory === '' ) {
			throw new ConfigException(
				'$wgRequestImportFileBackend or $wgRequestImportDirectory must be set'
			);
		}

		return new FSFileBackend( [
			'name' => 'requestimport-backend',
			'wikiId' => WikiMap::getCurrentWikiId(),
			'lockManager' => new NullLockManager( [] ),
			'containerPaths' => [ self::CONTAINER => $directory ],
			'fileMode' => 0o640,
			'directoryMode' => 0o750,
		] );
	}
}
