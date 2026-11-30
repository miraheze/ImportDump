<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Maintenance;

use MediaWiki\Maintenance\Maintenance;
use Miraheze\RequestImport\Storage\RequestStorage;
use Wikimedia\FileBackend\FileBackend;
use Wikimedia\FileBackend\FSFile\FSFile;
use function array_chunk;
use function count;
use function max;

class MigrateFiles extends Maintenance {

	/** The directory that the files were kept in, in the public zone of the local repo. */
	private const string OLD_DIRECTORY = 'ImportDump';

	public function __construct() {
		parent::__construct();

		$this->addDescription(
			'Copies the stored files of the requests from the public zone of the local repo to the file backend ' .
			'of $wgRequestImportFileBackend or $wgRequestImportDirectory.'
		);

		$this->addOption( 'delete', 'Delete each file from the public zone once it is copied.' );
		$this->addOption( 'dry-run', 'List how many files would be copied without copying them.' );

		$this->setBatchSize( 100 );
		$this->requireExtension( 'RequestImport' );
	}

	public function execute(): void {
		$services = $this->getServiceContainer();
		$repo = $services->getRepoGroup()->getLocalRepo();
		$target = $services->get( 'RequestImport.Storage' );
		'@phan-var RequestStorage $target';

		$source = $repo->getBackend();
		$directory = $repo->getZonePath( 'public' ) . '/' . self::OLD_DIRECTORY;

		$files = $source->getFileList( [ 'dir' => $directory, 'topOnly' => false ] );
		if ( $files === null ) {
			$this->fatalError( "Could not list the files in $directory." );
		}

		$names = [];
		foreach ( $files as $file ) {
			$names[] = (string)$file;
		}

		if ( $this->hasOption( 'dry-run' ) ) {
			$this->output( 'Would copy ' . count( $names ) . " file(s) from $directory.\n" );
			return;
		}

		$delete = $this->hasOption( 'delete' );
		$copied = 0;
		$failed = 0;

		foreach ( array_chunk( $names, max( 1, $this->getBatchSize() ) ) as $batch ) {
			$sources = [];
			foreach ( $batch as $name ) {
				$sources[$name] = "$directory/$name";
			}

			// The copies are keyed by the path that they were read from.
			$copies = $source->getLocalCopyMulti( [ 'srcs' => $sources ] );

			foreach ( $sources as $name => $path ) {
				$copy = $copies[$path] ?? null;
				if ( $copy instanceof FSFile && $this->copyFile( $target, $copy, $name ) ) {
					$copied++;
					if ( $delete ) {
						$source->quickDelete( [ 'src' => $path, 'ignoreMissingSource' => true ] );
					}

					continue;
				}

				$this->error( "Failed to copy $name." );
				$failed++;
			}

			$this->output( "Copied $copied file(s) so far.\n" );
		}

		$this->output( "Copied $copied file(s). $failed failure(s).\n" );
	}

	private function copyFile( RequestStorage $target, FSFile $copy, string $name ): bool {
		$destination = $target->getPath( $name );
		if ( !$target->prepare( FileBackend::parentStoragePath( $destination ) )->isOK() ) {
			return false;
		}

		return $target->getBackend()->quickStore( [
			'src' => $copy->getPath(),
			'dst' => $destination,
			'overwrite' => true,
		] )->isOK();
	}
}

// @codeCoverageIgnoreStart
return MigrateFiles::class;
// @codeCoverageIgnoreEnd
