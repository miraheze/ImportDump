<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use InvalidArgumentException;
use MediaWiki\CommentStore\CommentStore;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\FileRepo\RepoGroup;
use MediaWiki\MainConfigNames;
use MediaWiki\Upload\UploadVerification;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\ExternalUserNames;
use MediaWiki\Utils\MWFileProps;
use Miraheze\RequestImport\ConfigNames;
use Wikimedia\FileBackend\FSFile\TempFSFileFactory;
use Wikimedia\Mime\MimeAnalyzer;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function array_map;
use function array_values;
use function dirname;
use function hash_equals;
use function html_entity_decode;
use function http_build_query;
use function in_array;
use function is_int;
use function is_string;
use function ltrim;
use function parse_str;
use function parse_url;
use function pathinfo;
use function preg_match;
use function preg_match_all;
use function preg_replace;
use function rtrim;
use function sha1_file;
use function str_pad;
use function str_starts_with;
use function strlen;
use function strtolower;
use function wfTimestamp;
use function Wikimedia\base_convert;
use const ENT_QUOTES;
use const PATHINFO_EXTENSION;
use const PATHINFO_FILENAME;
use const PHP_URL_HOST;
use const PHP_URL_PORT;
use const PHP_URL_QUERY;
use const PHP_URL_SCHEME;
use const STR_PAD_LEFT;

/**
 * Keeps the files that were deleted on the wiki that is imported, so that they can be restored. What is known of each
 * version is put in the table of deleted files, and its file is saved where the wiki keeps deleted files. The
 * wiki gives a deleted file to a login that may restore it, through its page for restoring.
 */
class RemoteDeletedFileImporter {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::RemoteMaxFileSize,
		MainConfigNames::FileExtensions,
		MainConfigNames::ProhibitedFileExtensions,
	];

	private readonly MWFileProps $fileProps;

	public function __construct(
		private readonly ActorNormalization $actorNormalization,
		private readonly CommentStore $commentStore,
		private readonly IConnectionProvider $connectionProvider,
		MimeAnalyzer $mimeAnalyzer,
		private readonly RemoteFileReader $reader,
		private readonly RemoteUserResolver $userResolver,
		private readonly RepoGroup $repoGroup,
		private readonly ServiceOptions $options,
		private readonly TempFSFileFactory $tempFSFileFactory,
		private readonly UploadVerification $uploadVerification,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
		$this->fileProps = new MWFileProps( $mimeAnalyzer );
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl
	 * @param ExternalUserNames $userNames
	 * @param string $imagesUrl The address of the folder of images of the wiki, which has its deleted files in a
	 *  folder of its own, or empty to take them from its page for restoring a file.
	 * @param callable(): void $onFile Called after each file has been done, which is the time to commit.
	 * @return array{added: int, skipped: int, missing: int, denied: string} How many versions were put in the table,
	 *  how many could not be, how many of those that are in the table have no file, as the wiki did not give it, and
	 *  what the wiki said if it did not let the deleted files be read, which is empty if it did.
	 * @throws RemoteWikiException If the wiki cannot be read any more, such as when it limits the requests.
	 */
	public function import(
		RemoteFetcher $fetcher,
		string $apiUrl,
		ExternalUserNames $userNames,
		string $imagesUrl,
		callable $onFile
	): array {
		$result = [ 'added' => 0, 'skipped' => 0, 'missing' => 0, 'denied' => '' ];
		$group = [];

		try {
			foreach ( $this->reader->readDeleted( $fetcher, $apiUrl ) as $batch ) {
				$result['skipped'] += $batch['skipped'];

				foreach ( $batch['files'] as $file ) {
					// The versions of a file come together, and the page that has their files is one for the file.
					if ( $group && $group[0]->name !== $file->name ) {
						$this->importFile( $fetcher, $apiUrl, $userNames, $imagesUrl, $group, $result );
						$onFile();
						$group = [];
					}

					$group[] = $file;
				}
			}
		} catch ( RemoteWikiException $e ) {
			if ( $e->kind !== PreflightProblemKind::PermissionDenied ) {
				throw $e;
			}

			$result['denied'] = $e->getMessage();
		}

		if ( $group ) {
			$this->importFile( $fetcher, $apiUrl, $userNames, $imagesUrl, $group, $result );
			$onFile();
		}

		return $result;
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param string $apiUrl
	 * @param ExternalUserNames $userNames
	 * @param string $imagesUrl
	 * @param list<RemoteDeletedFile> $versions The versions of one file.
	 * @param array{added: int, skipped: int, missing: int, denied: string} &$result
	 */
	private function importFile(
		RemoteFetcher $fetcher,
		string $apiUrl,
		ExternalUserNames $userNames,
		string $imagesUrl,
		array $versions,
		array &$result
	): void {
		$links = null;

		foreach ( $versions as $version ) {
			$key = $this->getStorageKey( $version );
			if ( $key === null ) {
				$result['skipped']++;
				continue;
			}

			if ( $this->addRow( $version, $key, $userNames ) ) {
				$result['added']++;
			}

			$path = $this->getPath( $key );
			if ( $path === null ) {
				$result['skipped']++;
				continue;
			}

			if ( $this->repoGroup->getLocalRepo()->fileExists( $path ) ) {
				continue;
			}

			if ( $imagesUrl !== '' ) {
				$url = $this->getImagesAddress( $imagesUrl, $key );
			} else {
				// The page is only read for a file that is not here yet, and once for all of its versions.
				$links ??= $this->readLinks( $fetcher, $apiUrl, $version->name );
				$url = $this->findLink( $links, $key );
			}

			if ( !$this->saveFile( $fetcher, $apiUrl, $url, $version, $key, $path ) ) {
				$result['missing']++;
			}
		}
	}

	/** @return ?string Null if the file has no extension to make a key of, which no file of a wiki lacks. */
	private function getStorageKey( RemoteDeletedFile $version ): ?string {
		$extension = strtolower( pathinfo( $version->name, PATHINFO_EXTENSION ) );
		// The wiki keeps the files with these extensions under another one.
		$extension = match ( $extension ) {
			'jpeg' => 'jpg',
			'ogv' => 'ogg',
			default => $extension,
		};

		if ( $extension === '' ) {
			return null;
		}

		return ltrim( base_convert( $version->sha1, 16, 36, 40 ), '0' ) . '.' . $extension;
	}

	private function getPath( string $key ): ?string {
		$repo = $this->repoGroup->getLocalRepo();
		$zone = $repo->getZonePath( 'deleted' );
		if ( $zone === false ) {
			return null;
		}

		try {
			return $zone . '/' . $repo->getDeletedHashPath( $key ) . $key;
		} catch ( InvalidArgumentException ) {
			return null;
		}
	}

	/** @return bool Whether the version was added, which is not so if the table has it already. */
	private function addRow( RemoteDeletedFile $version, string $key, ExternalUserNames $userNames ): bool {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$timestamp = $dbw->timestamp( (string)wfTimestamp( TimestampFormat::MW, $version->timestamp ) );

		$exists = $dbw->newSelectQueryBuilder()
			->select( '1' )
			->from( 'filearchive' )
			->where( [
				'fa_name' => $version->name,
				'fa_storage_key' => $key,
				'fa_timestamp' => $timestamp,
			] )
			->caller( __METHOD__ )
			->fetchField();

		if ( $exists ) {
			return false;
		}

		$row = [
			'fa_name' => $version->name,
			'fa_archive_name' => null,
			'fa_storage_group' => 'deleted',
			'fa_storage_key' => $key,
			'fa_sha1' => base_convert( $version->sha1, 16, 36, 31 ),
			'fa_deleted_timestamp' => null,
			'fa_size' => $version->size,
			'fa_width' => $version->width,
			'fa_height' => $version->height,
			'fa_metadata' => $version->metadata,
			'fa_bits' => $version->bitDepth,
			'fa_media_type' => $version->mediaType === '' ? null : $version->mediaType,
			'fa_major_mime' => $version->majorMime,
			'fa_minor_mime' => $version->minorMime,
			'fa_actor' => $this->actorNormalization->acquireActorId(
				$this->userResolver->resolve( $version->user, $userNames ),
				$dbw
			),
			'fa_timestamp' => $timestamp,
			'fa_deleted' => $version->deleted,
		] + $this->commentStore->insert( $dbw, 'fa_description', $version->comment ) +
			$this->commentStore->insert( $dbw, 'fa_deleted_reason', '' );

		$dbw->newInsertQueryBuilder()
			->insertInto( 'filearchive' )
			->row( $row )
			->caller( __METHOD__ )
			->execute();

		return true;
	}

	/**
	 * Reads the addresses that the page for restoring a file gives its versions at.
	 *
	 * @return list<string> The addresses, which need the login that read them.
	 */
	private function readLinks( RemoteFetcher $fetcher, string $apiUrl, string $name ): array {
		$index = preg_replace( '/api\.php$/', 'index.php', $apiUrl );
		if ( $index === null || $index === $apiUrl ) {
			return [];
		}

		try {
			$html = $fetcher->fetch( $index . '?' . http_build_query( [
				'title' => 'Special:Undelete',
				'target' => "File:$name",
			] ) );
		} catch ( RemoteWikiException $e ) {
			if ( $e->kind === PreflightProblemKind::RateLimited ) {
				throw $e;
			}

			return [];
		}

		preg_match_all( '/<a\s[^>]*href="([^"]+)"/i', $html, $matches );

		$links = [];
		foreach ( $matches[1] as $href ) {
			$link = html_entity_decode( $href, ENT_QUOTES );
			if ( !preg_match( '/[?&]file=/', $link ) || !preg_match( '/[?&]token=/', $link ) ) {
				continue;
			}

			$absolute = $this->makeAbsolute( $apiUrl, $link );
			if ( $absolute !== null ) {
				$links[] = $absolute;
			}
		}

		return array_values( $links );
	}

	/** Gives an address that is written from the root, or with no scheme, with the scheme and host of the wiki. */
	private function makeAbsolute( string $apiUrl, string $link ): ?string {
		if ( str_starts_with( $link, 'https://' ) || str_starts_with( $link, 'http://' ) ) {
			return $link;
		}

		$scheme = parse_url( $apiUrl, PHP_URL_SCHEME );
		$host = parse_url( $apiUrl, PHP_URL_HOST );
		$port = parse_url( $apiUrl, PHP_URL_PORT );
		if ( !is_string( $scheme ) || !is_string( $host ) ) {
			return null;
		}

		if ( str_starts_with( $link, '//' ) ) {
			return "$scheme:$link";
		}

		return str_starts_with( $link, '/' ) ?
			"$scheme://$host" . ( is_int( $port ) ? ":$port" : '' ) . $link :
			null;
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param string $apiUrl
	 * @param ?string $url Where the file is read from, or null if there is no address for it.
	 * @param RemoteDeletedFile $version
	 * @param string $key
	 * @param string $path Where the file is kept on this wiki.
	 * @return bool Whether the file was saved.
	 */
	private function saveFile(
		RemoteFetcher $fetcher,
		string $apiUrl,
		?string $url,
		RemoteDeletedFile $version,
		string $key,
		string $path
	): bool {
		$maxSize = (int)$this->options->get( ConfigNames::RemoteMaxFileSize );
		if ( $url === null || $version->size > $maxSize ) {
			return false;
		}

		$extension = strtolower( pathinfo( $key, PATHINFO_EXTENSION ) );
		$tempFile = $this->tempFSFileFactory->newTempFSFile( 'requestimport-deleted', $extension );
		if ( !$tempFile ) {
			return false;
		}

		try {
			$fetcher->download( $url, $tempFile->getPath(), $maxSize, null );
		} catch ( RemoteWikiException $e ) {
			if ( $e->kind === PreflightProblemKind::RateLimited ) {
				throw $e;
			}

			return false;
		}

		// A page that says the file is not there is not the file, which the hash shows, except where the files are
		// known not to have the hash that the wiki gives.
		if ( !RemotePlatforms::find( $apiUrl )->ignoresHash() ) {
			$actual = sha1_file( $tempFile->getPath() );
			$expected = str_pad( strtolower( $version->sha1 ), 40, '0', STR_PAD_LEFT );
			if ( $actual === false || !hash_equals( $actual, $expected ) ) {
				return false;
			}
		}

		// A file that is kept here can be restored, which makes it a file of the wiki, so it must pass what an
		// upload has to pass.
		$props = $this->fileProps->getPropsFromPath( $tempFile->getPath(), $extension );
		if (
			!$this->isAllowedExtension( $extension ) ||
			$this->uploadVerification->detectVirus( $tempFile->getPath() ) ||
			$this->uploadVerification->verifyFile( $tempFile->getPath(), $extension, $props ) !== true
		) {
			return false;
		}

		$repo = $this->repoGroup->getLocalRepo();
		$repo->getBackend()->prepare( [ 'dir' => dirname( $path ), 'noAccess' => true, 'noListing' => true ] );

		return $repo->quickImport( $tempFile->getPath(), $path )->isOK();
	}

	private function isAllowedExtension( string $extension ): bool {
		if ( $extension === '' ) {
			return false;
		}

		$allowed = array_map( strtolower( ... ), $this->options->get( MainConfigNames::FileExtensions ) );
		$prohibited = array_map( strtolower( ... ), $this->options->get( MainConfigNames::ProhibitedFileExtensions ) );

		return in_array( $extension, $allowed, true ) && !in_array( $extension, $prohibited, true );
	}

	/** The address of a deleted file in the folder of images, where the first three letters of its key are folders. */
	private function getImagesAddress( string $imagesUrl, string $key ): ?string {
		if ( strlen( $key ) < 3 ) {
			return null;
		}

		return rtrim( $imagesUrl, '/' ) . "/deleted/$key[0]/$key[1]/$key[2]/$key";
	}

	/** @param list<string> $links */
	private function findLink( array $links, string $key ): ?string {
		$wanted = ltrim( pathinfo( $key, PATHINFO_FILENAME ), '0' );

		foreach ( $links as $link ) {
			parse_str( (string)parse_url( $link, PHP_URL_QUERY ), $query );
			$file = is_string( $query['file'] ?? null ) ? $query['file'] : '';

			// The wiki can have a zero more or less in front of the key than the key that is made here.
			if ( $file !== '' && ltrim( pathinfo( $file, PATHINFO_FILENAME ), '0' ) === $wanted ) {
				return $link;
			}
		}

		return null;
	}
}
