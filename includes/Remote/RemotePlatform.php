<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function array_map;
use function parse_url;
use function preg_match;
use function str_contains;
use function str_ends_with;
use function stripos;
use function strtolower;
use function strtoupper;
use const PHP_URL_HOST;
use const PHP_URL_PATH;

/**
 * What is known about a service that hosts many wikis, which is where their APIs are and how fast they can be read.
 * A wiki that is not on one is read as it is, with no pause between requests.
 */
final readonly class RemotePlatform {

	public const string FANDOM_LOGIN_URL = 'https://services.fandom.com/mobile-fandom-app/fandom-auth/login';

	private const string FANDOM_REFERER = 'https://fandom.com';

	/** A path that starts with a language code, as the wikis of those services in other languages do. */
	private const string LANGUAGE_PATH = '#^/([a-z]{2,3}(?:-[a-z]{2,8})?)(?:/|$)#';

	/**
	 * @param string $name
	 * @param list<string> $domains The domains of the service. A wiki on a subdomain of one is on the service.
	 * @param list<string> $apiPaths Where the API can be, from the most likely, after the language of the wiki.
	 * @param int $delay How many milliseconds to wait between two requests to the wiki.
	 * @param list<int> $retryDelays How many seconds to wait before each try again, when the wiki says to slow down.
	 */
	public function __construct(
		public string $name,
		public array $domains,
		public array $apiPaths,
		public int $delay,
		public array $retryDelays,
	) {
	}

	/** What a wiki that is on no service is read with. */
	public static function newGeneric(): self {
		return new self( 'generic', [], [], 0, [] );
	}

	/**
	 * The address to download a file from. Fandom serves a smaller, lossy copy unless it is asked for the
	 * original, except for WebP files, which it would turn into PNG and are asked for by their format instead.
	 */
	public function getFileUrl( string $url ): string {
		if ( $this->name !== 'fandom' || stripos( $url, '.webp' ) !== false ) {
			return $url;
		}

		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . 'format=original';
	}

	/**
	 * The address to download a file from, which also has the time, so that the newest version of the file is
	 * served and not one that a cache kept. Fandom uses a parameter named cb already, so this one is another.
	 */
	public function getDownloadUrl( string $url, int $time ): string {
		$url = $this->getFileUrl( $url );
		return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . "purge=$time";
	}

	/** What the files of the service are asked for from, or null if they are asked for from nowhere. */
	public function getReferer(): ?string {
		return $this->name === 'fandom' ? self::FANDOM_REFERER : null;
	}

	/**
	 * Whether a file can be a different one than the wiki says, as Fandom optimises what it serves, so that
	 * a hash that is not the same is no reason to leave the file out.
	 */
	public function ignoresHash(): bool {
		return $this->name === 'fandom';
	}

	/**
	 * Where to log in, for a service that does not use the login of MediaWiki, or null for one that does.
	 * What it is given is the username and the password, and the cookies that it answers with are what logs in.
	 */
	public function getLoginUrl(): ?string {
		return $this->name === 'fandom' ? self::FANDOM_LOGIN_URL : null;
	}

	/** Whether a file links to a video on another site, which Fandom lists as a file with nothing to download. */
	public function isLinkedVideo( string $mime, string $mediaType ): bool {
		return $this->name === 'fandom' && $mime === 'video/youtube' && strtoupper( $mediaType ) === 'VIDEO';
	}

	public function matches( string $url ): bool {
		$host = strtolower( (string)parse_url( $url, PHP_URL_HOST ) );
		foreach ( $this->domains as $domain ) {
			if ( $host === $domain || str_ends_with( $host, ".$domain" ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The addresses that the API of the wiki of an address can have, which are tried before the usual ones.
	 *
	 * @return list<string>
	 */
	public function getApiCandidates( string $url ): array {
		$origin = RemoteUrl::getOrigin( $url );
		if ( $origin === null || !$this->matches( $url ) ) {
			return [];
		}

		$language = '';
		if ( preg_match( self::LANGUAGE_PATH, (string)parse_url( $url, PHP_URL_PATH ), $matches ) ) {
			$first = $matches[1];
			if ( $first !== 'api' ) {
				$language = "/$first";
			}
		}

		return array_map(
			static fn ( string $path ): string => $origin . $language . $path,
			$this->apiPaths
		);
	}
}
