<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function explode;
use function http_build_query;
use function in_array;
use function is_array;
use function is_string;
use function json_decode;
use function parse_url;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function str_ends_with;
use const PHP_URL_PATH;

class RemoteWikiClient {

	private const int MAX_CANDIDATES = 4;

	/** The problems of one address that still leave the next address worth trying. */
	private const array NEXT_CANDIDATE_KINDS = [
		PreflightProblemKind::ApiNotFound,
		PreflightProblemKind::BadResponse,
		PreflightProblemKind::Unreachable,
	];

	public function __construct(
		private readonly RemoteFetcher $fetcher,
	) {
	}

	/**
	 * Finds the API of the wiki that an address belongs to, and reads what the wiki says about itself.
	 *
	 * @param string $url
	 * @param ?RemoteCredentials $credentials The login to read the wiki with, or null to read it without.
	 *  A login is only sent to the wiki that the address is on, whatever that wiki links to.
	 * @throws RemoteWikiException If there is no wiki that can be read.
	 */
	public function connect( string $url, ?RemoteCredentials $credentials ): RemoteWikiInfo {
		$last = new RemoteWikiException( PreflightProblemKind::ApiNotFound, "No API was found for $url" );
		$origin = RemoteUrl::getOrigin( $url );
		foreach ( $this->getCandidates( $url ) as $candidate ) {
			if ( $credentials !== null && RemoteUrl::getOrigin( $candidate ) !== $origin ) {
				continue;
			}

			try {
				$fetcher = $credentials === null ? $this->fetcher : $this->openSession( $candidate, $credentials );
				return $this->readSiteInfo( $fetcher, $candidate );
			} catch ( RemoteWikiException $e ) {
				if ( !in_array( $e->kind, self::NEXT_CANDIDATE_KINDS, true ) ) {
					throw $e;
				}

				$last = $e;
			}
		}

		throw $last;
	}

	/**
	 * What to read a wiki with: a login if one is given, and the plain fetcher if not.
	 *
	 * @throws RemoteWikiException
	 */
	public function openReader( string $apiUrl, ?RemoteCredentials $credentials ): RemoteFetcher {
		return $credentials === null ? $this->fetcher : $this->openSession( $apiUrl, $credentials );
	}

	/**
	 * Logs in to a wiki, and gives the fetcher that is logged in, which is the one to read the wiki with.
	 *
	 * @throws RemoteWikiException If the wiki does not give a login, such as when it refuses the password.
	 */
	public function openSession( string $apiUrl, RemoteCredentials $credentials ): RemoteFetcher {
		$loginUrl = RemotePlatforms::find( $apiUrl )->getLoginUrl();
		if ( $loginUrl !== null ) {
			return $this->openServiceSession( $apiUrl, $loginUrl, $credentials );
		}

		$session = $this->fetcher->newSession();

		$tokens = $this->query( $session, $apiUrl, [ 'meta' => 'tokens', 'type' => 'login' ] );
		$token = $tokens['query']['tokens']['logintoken'] ?? null;
		if ( !is_string( $token ) ) {
			throw new RemoteWikiException( PreflightProblemKind::BadResponse, "$apiUrl did not give a login token" );
		}

		$response = $this->decode(
			$apiUrl,
			$session->post( $apiUrl, [
				'action' => 'login',
				'format' => 'json',
				'formatversion' => 2,
				'lgname' => $credentials->username,
				'lgpassword' => $credentials->password,
				'lgtoken' => $token,
			] )
		);

		$result = is_array( $response['login'] ?? null ) ? ( $response['login']['result'] ?? null ) : null;
		if ( $result !== 'Success' ) {
			throw new RemoteWikiException( PreflightProblemKind::LoginFailed, "$apiUrl refused the login" );
		}

		return $session;
	}

	/**
	 * Logs in to a service that has a login of its own, which gives the cookies that the wikis of the service
	 * accept, and then makes sure that the wiki does see the login.
	 *
	 * @throws RemoteWikiException If the service refuses the login, or the wiki does not see it.
	 */
	private function openServiceSession(
		string $apiUrl,
		string $loginUrl,
		RemoteCredentials $credentials
	): RemoteFetcher {
		$session = $this->fetcher->newSession();

		try {
			$session->post( $loginUrl, [
				'username' => $credentials->username,
				'password' => $credentials->password,
			] );
		} catch ( RemoteWikiException $e ) {
			// A service that is busy or limits the requests can be asked again later, but a refusal is final.
			if ( $e->transient || $e->kind === PreflightProblemKind::RateLimited ) {
				throw $e;
			}

			throw new RemoteWikiException( PreflightProblemKind::LoginFailed, "$loginUrl refused the login" );
		}

		$info = $this->query( $session, $apiUrl, [ 'meta' => 'userinfo' ] );
		$user = $info['query']['userinfo'] ?? null;
		if ( !is_array( $user ) || ( $user['anon'] ?? false ) === true ) {
			throw new RemoteWikiException( PreflightProblemKind::LoginFailed, "$apiUrl did not see the login" );
		}

		return $session;
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param string $apiUrl
	 * @param array<string, string|int> $params
	 * @return array<string, mixed>
	 * @throws RemoteWikiException
	 */
	public function query( RemoteFetcher $fetcher, string $apiUrl, array $params ): array {
		$parameters = array_merge( [ 'action' => 'query', 'format' => 'json', 'formatversion' => 2 ], $params );
		$response = $this->decode( $apiUrl, $fetcher->fetch( $apiUrl . '?' . http_build_query( $parameters ) ) );

		$error = is_array( $response['error'] ?? null ) ? $response['error'] : [];
		if ( isset( $error['code'] ) ) {
			$kind = match ( $error['code'] ) {
				'permissiondenied' => PreflightProblemKind::PermissionDenied,
				'readapidenied' => PreflightProblemKind::PrivateWiki,
				default => PreflightProblemKind::BadResponse,
			};

			$asked = $params['list'] ?? $params['prop'] ?? $params['meta'] ?? $params['generator'] ?? 'a query';
			throw new RemoteWikiException( $kind, "$apiUrl answered with the error {$error['code']} for $asked" );
		}

		return $response;
	}

	/**
	 * @return array<string, mixed>
	 * @throws RemoteWikiException If the body is not JSON of the API.
	 */
	private function decode( string $apiUrl, string $body ): array {
		$response = json_decode( $body, true );
		if ( !is_array( $response ) ) {
			throw new RemoteWikiException( PreflightProblemKind::BadResponse, "$apiUrl did not answer with JSON" );
		}

		return $response;
	}

	/** @throws RemoteWikiException */
	private function readSiteInfo( RemoteFetcher $fetcher, string $apiUrl ): RemoteWikiInfo {
		$response = $this->query( $fetcher, $apiUrl, [
			'meta' => 'siteinfo',
			'siprop' => 'general|namespaces|rightsinfo|statistics|extensions',
		] );

		return RemoteWikiInfo::newFromSiteInfo( $apiUrl, $response );
	}

	/** @return list<string> The addresses that could be the API, from the most to the least likely. */
	private function getCandidates( string $url ): array {
		$path = (string)parse_url( $url, PHP_URL_PATH );
		if ( str_ends_with( $path, '/api.php' ) ) {
			return [ explode( '?', $url, 2 )[0] ];
		}

		// A service that hosts many wikis has its APIs in known places, which saves reading the page.
		$candidates = RemotePlatforms::find( $url )->getApiCandidates( $url );
		$advertised = $candidates === [] ? $this->findAdvertisedApi( $url ) : null;
		if ( $advertised !== null ) {
			$candidates[] = $advertised;
		}

		$origin = RemoteUrl::getOrigin( $url );
		if ( $origin !== null ) {
			$candidates[] = "$origin/w/api.php";
			$candidates[] = "$origin/api.php";
		}

		return array_slice( array_values( array_unique( $candidates ) ), 0, self::MAX_CANDIDATES );
	}

	/**
	 * Reads the address that a wiki page gives for its own API, in a link of the head.
	 *
	 * @throws RemoteWikiException If the page cannot be fetched at all, such as for an address that is refused.
	 */
	private function findAdvertisedApi( string $url ): ?string {
		try {
			$html = $this->fetcher->fetch( $url );
		} catch ( RemoteWikiException $e ) {
			if ( !in_array( $e->kind, self::NEXT_CANDIDATE_KINDS, true ) ) {
				throw $e;
			}

			return null;
		}

		preg_match_all( '/<link\b[^>]*>/i', $html, $links );
		foreach ( $links[0] as $link ) {
			if (
				!preg_match( '/\brel\s*=\s*["\']EditURI["\']/i', $link ) ||
				!preg_match( '/\bhref\s*=\s*["\']([^"\']+)["\']/i', $link, $matches )
			) {
				continue;
			}

			$href = RemoteUrl::resolve( $url, $matches[1] );
			if ( $href === null ) {
				continue;
			}

			$apiPath = (string)parse_url( $href, PHP_URL_PATH );
			if ( str_ends_with( $apiPath, '/api.php' ) ) {
				return str_contains( $href, '?' ) ? explode( '?', $href, 2 )[0] : $href;
			}
		}

		return null;
	}
}
