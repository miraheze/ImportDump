<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function is_array;
use function is_string;
use function sort;
use function str_starts_with;

final readonly class RemoteWikiInfo {

	/**
	 * @param string $apiUrl The address of the api.php of the wiki.
	 * @param string $siteName
	 * @param string $generator The software and version, for example "MediaWiki 1.43.0".
	 * @param string $language The content language code.
	 * @param string $rightsText The name of the license, as the wiki gives it.
	 * @param string $rightsUrl The address of the license, as the wiki gives it.
	 * @param int $pages How many pages the wiki has, of any kind.
	 * @param int $revisions How many edits the wiki has had.
	 * @param int $files How many files were uploaded.
	 * @param array<int, array{name: string, canonical: string, content: bool}> $namespaces By namespace ID.
	 * @param list<string> $extensions The names of the installed extensions, in order.
	 */
	public function __construct(
		public string $apiUrl,
		public string $siteName,
		public string $generator,
		public string $language,
		public string $rightsText,
		public string $rightsUrl,
		public int $pages,
		public int $revisions,
		public int $files,
		public array $namespaces,
		public array $extensions,
	) {
	}

	/**
	 * @param string $apiUrl
	 * @param array<string, mixed> $response The answer to a siteinfo query with format version 2.
	 * @throws RemoteWikiException If the answer is not from MediaWiki.
	 */
	public static function newFromSiteInfo( string $apiUrl, array $response ): self {
		$query = $response['query'] ?? null;
		$general = is_array( $query ) ? ( $query['general'] ?? null ) : null;
		if (
			!is_array( $general ) ||
			!is_string( $general['generator'] ?? null ) ||
			!str_starts_with( $general['generator'], 'MediaWiki' )
		) {
			throw new RemoteWikiException( PreflightProblemKind::ApiNotFound, "$apiUrl is not a MediaWiki API" );
		}

		$rights = is_array( $query['rightsinfo'] ?? null ) ? $query['rightsinfo'] : [];
		$statistics = is_array( $query['statistics'] ?? null ) ? $query['statistics'] : [];

		$namespaces = [];
		$namespaceData = is_array( $query['namespaces'] ?? null ) ? $query['namespaces'] : [];
		foreach ( $namespaceData as $id => $namespace ) {
			if ( !is_array( $namespace ) ) {
				continue;
			}

			$namespaces[(int)$id] = [
				'name' => (string)( $namespace['name'] ?? '' ),
				'canonical' => (string)( $namespace['canonical'] ?? '' ),
				'content' => (bool)( $namespace['content'] ?? false ),
			];
		}

		$extensions = [];
		$extensionData = is_array( $query['extensions'] ?? null ) ? $query['extensions'] : [];
		foreach ( $extensionData as $extension ) {
			if ( is_array( $extension ) && is_string( $extension['name'] ?? null ) ) {
				$extensions[] = $extension['name'];
			}
		}

		sort( $extensions );

		return new self(
			$apiUrl,
			(string)( $general['sitename'] ?? '' ),
			$general['generator'],
			(string)( $general['lang'] ?? '' ),
			(string)( $rights['text'] ?? '' ),
			(string)( $rights['url'] ?? '' ),
			(int)( $statistics['pages'] ?? 0 ),
			(int)( $statistics['edits'] ?? 0 ),
			(int)( $statistics['images'] ?? 0 ),
			$namespaces,
			$extensions
		);
	}
}
