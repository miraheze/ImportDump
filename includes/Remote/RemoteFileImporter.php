<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use MediaWiki\Upload\UploadVerification;
use MediaWiki\User\ExternalUserNames;
use MediaWiki\Utils\MWFileProps;
use Miraheze\RequestImport\ConfigNames;
use Wikimedia\FileBackend\FSFile\TempFSFileFactory;
use Wikimedia\Mime\MimeAnalyzer;
use Wikimedia\Timestamp\TimestampFormat;
use function array_map;
use function hash_equals;
use function in_array;
use function max;
use function pathinfo;
use function sha1_file;
use function str_pad;
use function strtolower;
use function wfTimestamp;
use const NS_FILE;
use const PATHINFO_EXTENSION;
use const STR_PAD_LEFT;

/**
 * Downloads the files of a wiki with every version of them, and uploads them to this wiki oldest first,
 * so that the older ones are kept as the history of the file. Each version is checked as an upload is.
 * A version that cannot be imported is left out and counted, and the rest is kept.
 */
class RemoteFileImporter {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::RemoteMaxFileSize,
		MainConfigNames::FileExtensions,
		MainConfigNames::ProhibitedFileExtensions,
	];

	private readonly MWFileProps $fileProps;

	public function __construct(
		MimeAnalyzer $mimeAnalyzer,
		private readonly RemoteFileReader $reader,
		private readonly RemoteUserResolver $userResolver,
		private readonly RepoGroup $repoGroup,
		private readonly ServiceOptions $options,
		private readonly TempFSFileFactory $tempFSFileFactory,
		private readonly TitleFactory $titleFactory,
		private readonly UploadVerification $uploadVerification,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
		$this->fileProps = new MWFileProps( $mimeAnalyzer );
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param array<int, array{name: string, canonical: string, content: bool}> $namespaces Those of the wiki.
	 * @param ExternalUserNames $userNames
	 * @param ?string $since Only the files with a version from this time on, or null for all of them.
	 * @param callable(string, int): void $onFile Called after each file has been done, with the time of the newest
	 *  version that was read so far, as the wiki writes it, and how many files are done. It is the time to commit.
	 * @return array{added: int, skipped: int, latest: string} How many versions were uploaded, how many were
	 *  left out, and the time of the newest version that was read, as the wiki writes it, or empty if none was.
	 * @throws RemoteWikiException If the wiki cannot be read any more, such as when it limits the requests.
	 */
	public function import(
		RemoteFetcher $fetcher,
		string $apiUrl,
		array $namespaces,
		ExternalUserNames $userNames,
		?string $since,
		callable $onFile
	): array {
		$namespaceName = $namespaces[NS_FILE]['name'] ?? 'File';
		$added = 0;
		$skipped = 0;
		$latest = '';
		$done = 0;

		foreach ( $this->reader->listNames( $fetcher, $apiUrl, $since ) as $name ) {
			$title = $this->titleFactory->makeTitleSafe( NS_FILE, $name );
			if ( $title === null ) {
				$skipped++;
				$onFile( $latest, ++$done );
				continue;
			}

			try {
				$read = $this->reader->getVersions( $fetcher, $apiUrl, $namespaceName, $name );
			} catch ( RemoteWikiException $e ) {
				if ( $e->kind === PreflightProblemKind::RateLimited ) {
					throw $e;
				}

				$skipped++;
				$onFile( $latest, ++$done );
				continue;
			}

			$skipped += $read['skipped'];
			foreach ( $read['versions'] as $version ) {
				$latest = max( $latest, $version->timestamp );
				$outcome = $this->importVersion( $fetcher, $title, $version, $userNames );
				if ( $outcome === true ) {
					$added++;
				} elseif ( $outcome === false ) {
					$skipped++;
				}
			}

			$onFile( $latest, ++$done );
		}

		return [ 'added' => $added, 'skipped' => $skipped, 'latest' => $latest ];
	}

	/** @return ?bool True if it was uploaded, false if it was left out and null if this wiki has it already. */
	private function importVersion(
		RemoteFetcher $fetcher,
		Title $title,
		RemoteFileVersion $version,
		ExternalUserNames $userNames
	): ?bool {
		$timestamp = wfTimestamp( TimestampFormat::MW, $version->timestamp );
		if ( $this->hasVersion( $title, $timestamp ) ) {
			return null;
		}

		$extension = strtolower( pathinfo( $version->name, PATHINFO_EXTENSION ) );
		if ( !$this->isAllowedExtension( $extension ) ) {
			return false;
		}

		$maxSize = (int)$this->options->get( ConfigNames::RemoteMaxFileSize );
		if ( $version->size > $maxSize ) {
			return false;
		}

		$tempFile = $this->tempFSFileFactory->newTempFSFile( 'requestimport-remote', $extension );
		if ( !$tempFile ) {
			return false;
		}

		try {
			$fetcher->download( $version->url, $tempFile->getPath(), $maxSize );
		} catch ( RemoteWikiException $e ) {
			if ( $e->kind === PreflightProblemKind::RateLimited ) {
				throw $e;
			}

			return false;
		}

		$path = $tempFile->getPath();
		if ( $version->sha1 !== '' && !$this->hasHash( $path, $version->sha1 ) ) {
			return false;
		}

		if ( $this->uploadVerification->detectVirus( $path ) ) {
			return false;
		}

		$props = $this->fileProps->getPropsFromPath( $path, $extension );
		if ( $this->uploadVerification->verifyFile( $path, $extension, $props ) !== true ) {
			return false;
		}

		$file = $this->repoGroup->getLocalRepo()->newFile( $title );
		$comment = $version->comment;
		$pageText = $version->comment;
		$status = $file->upload(
			$path,
			$comment,
			$pageText,
			0,
			$props,
			$timestamp,
			$this->userResolver->resolve( $version->user, $userNames ),
			[],
			// The page of the file comes with the pages, so it is not given another edit.
			false
		);

		return $status->isOK();
	}

	private function hasVersion( Title $title, string $timestamp ): bool {
		$file = $this->repoGroup->getLocalRepo()->newFile( $title );
		if ( !$file->exists() ) {
			return false;
		}

		if ( $file->getTimestamp() === $timestamp ) {
			return true;
		}

		foreach ( $file->getHistory() as $old ) {
			if ( $old->getTimestamp() === $timestamp ) {
				return true;
			}
		}

		return false;
	}

	private function hasHash( string $path, string $sha1 ): bool {
		$actual = sha1_file( $path );
		return $actual !== false && hash_equals( $actual, str_pad( strtolower( $sha1 ), 40, '0', STR_PAD_LEFT ) );
	}

	private function isAllowedExtension( string $extension ): bool {
		if ( $extension === '' ) {
			return false;
		}

		$allowed = array_map( strtolower( ... ), $this->options->get( MainConfigNames::FileExtensions ) );
		$prohibited = array_map( strtolower( ... ), $this->options->get( MainConfigNames::ProhibitedFileExtensions ) );

		return in_array( $extension, $allowed, true ) && !in_array( $extension, $prohibited, true );
	}
}
