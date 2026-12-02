<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWiki\Upload\UploadVerification;
use MediaWiki\Utils\MWFileProps;
use Wikimedia\Mime\MimeAnalyzer;
use function array_map;
use function in_array;
use function strtolower;

/** Decides whether a file of an imported wiki may be kept, by what an upload to this wiki has to pass. */
class RemoteFileVerifier {

	public const array CONSTRUCTOR_OPTIONS = [
		MainConfigNames::FileExtensions,
		MainConfigNames::ProhibitedFileExtensions,
	];

	private readonly MWFileProps $fileProps;

	public function __construct(
		MimeAnalyzer $mimeAnalyzer,
		private readonly ServiceOptions $options,
		private readonly UploadVerification $uploadVerification,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
		$this->fileProps = new MWFileProps( $mimeAnalyzer );
	}

	/** @param string $extension In lower case. */
	public function isAllowedExtension( string $extension ): bool {
		if ( $extension === '' ) {
			return false;
		}

		$allowed = array_map( strtolower( ... ), $this->options->get( MainConfigNames::FileExtensions ) );
		$prohibited = array_map( strtolower( ... ), $this->options->get( MainConfigNames::ProhibitedFileExtensions ) );

		return in_array( $extension, $allowed, true ) && !in_array( $extension, $prohibited, true );
	}

	/**
	 * @param string $path Where the file is.
	 * @param string $extension In lower case.
	 * @return ?array<string, mixed> What is known of the file, or null if it may not be kept.
	 */
	public function verify( string $path, string $extension ): ?array {
		if ( !$this->isAllowedExtension( $extension ) || $this->uploadVerification->detectVirus( $path ) ) {
			return null;
		}

		$props = $this->fileProps->getPropsFromPath( $path, $extension );
		return $this->uploadVerification->verifyFile( $path, $extension, $props ) === true ? $props : null;
	}
}
