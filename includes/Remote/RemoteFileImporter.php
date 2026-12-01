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
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function array_map;
use function hash_equals;
use function in_array;
use function intval;
use function max;
use function pathinfo;
use function sha1_file;
use function str_pad;
use function strtolower;
use function time;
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
		private readonly IConnectionProvider $connectionProvider,
		private readonly MimeAnalyzer $mimeAnalyzer,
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
	 * @param bool $dropUploadLogs Whether the log line that uploading a version makes is removed, as the lines of
	 *  the imported wiki are imported in their place.
	 * @param list<int> $pageIds Only the files that are the pages with these IDs on the imported wiki, or none to
	 *  import all of them. The time to start from is not used for these.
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
		bool $dropUploadLogs,
		array $pageIds,
		?string $since,
		callable $onFile
	): array {
		$namespaceName = $namespaces[NS_FILE]['name'] ?? 'File';
		$platform = RemotePlatforms::find( $apiUrl );
		$added = 0;
		$skipped = 0;
		$latest = '';
		$done = 0;

		$names = $pageIds ?
			$this->reader->listNamesByPageIds( $fetcher, $apiUrl, $pageIds ) :
			$this->reader->listNames( $fetcher, $apiUrl, $since );

		foreach ( $names as $name ) {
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
				$outcome = $this->importVersion( $fetcher, $platform, $title, $version, $userNames, $dropUploadLogs );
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
		RemotePlatform $platform,
		Title $title,
		RemoteFileVersion $version,
		ExternalUserNames $userNames,
		bool $dropUploadLogs
	): ?bool {
		$timestamp = wfTimestamp( TimestampFormat::MW, $version->timestamp );
		if ( $this->hasVersion( $title, $timestamp ) ) {
			return null;
		}

		// A video on another site is only listed as a file, so there is nothing of it to download.
		if ( $platform->isLinkedVideo( $version->mime, $version->mediaType ) ) {
			return false;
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
			$mime = $this->mimeAnalyzer->getMimeTypeFromExtensionOrNull( $extension );
			// Some services give another format than the one asked for, unless the format is named.
			$fetcher->download(
				$platform->getDownloadUrl( $version->url, time() ),
				$tempFile->getPath(),
				$maxSize,
				$mime === null ? null : "$mime,*/*;q=0.8"
			);
		} catch ( RemoteWikiException $e ) {
			if ( $e->kind === PreflightProblemKind::RateLimited ) {
				throw $e;
			}

			return false;
		}

		$path = $tempFile->getPath();
		if ( $version->sha1 !== '' && !$platform->ignoresHash() && !$this->hasHash( $path, $version->sha1 ) ) {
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
		$lastLog = $dropUploadLogs ? $this->getLastLogId() : 0;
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

		if ( $dropUploadLogs ) {
			$this->dropUploadLogs( $title, $lastLog );
		}

		return $status->isOK();
	}

	private function getLastLogId(): int {
		return (int)$this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( 'MAX(log_id)' )
			->from( 'logging' )
			->caller( __METHOD__ )
			->fetchField();
	}

	/** Removes the lines of the log that uploading made, which are those of the file that came after the last. */
	private function dropUploadLogs( Title $title, int $after ): void {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$ids = array_map( intval( ... ), $dbw->newSelectQueryBuilder()
			->select( 'log_id' )
			->from( 'logging' )
			->where( [
				'log_type' => 'upload',
				'log_namespace' => $title->getNamespace(),
				'log_title' => $title->getDBkey(),
			] )
			->andWhere( $dbw->expr( 'log_id', '>', $after ) )
			->caller( __METHOD__ )
			->fetchFieldValues() );

		if ( !$ids ) {
			return;
		}

		$fields = [
			'recentchanges' => 'rc_logid',
			'log_search' => 'ls_log_id',
			'change_tag' => 'ct_log_id',
			'logging' => 'log_id',
		];

		foreach ( $fields as $table => $field ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( $table )
				->where( [ $field => $ids ] )
				->caller( __METHOD__ )
				->execute();
		}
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
