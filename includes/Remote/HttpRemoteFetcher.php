<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Http\HttpRequestFactory;
use Miraheze\RequestImport\ConfigNames;
use function in_array;
use function is_string;
use function strlen;

class HttpRemoteFetcher implements RemoteFetcher {

	public const CONSTRUCTOR_OPTIONS = [
		ConfigNames::RemoteMaxResponseSize,
		ConfigNames::RemoteTimeout,
		ConfigNames::RemoteUserAgent,
	];

	private const int MAX_REDIRECTS = 3;

	private const array REDIRECT_STATUSES = [ 301, 302, 303, 307, 308 ];

	public function __construct(
		private readonly HttpRequestFactory $httpRequestFactory,
		private readonly RemoteUrlGuard $guard,
		private readonly ServiceOptions $options,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/** @inheritDoc */
	public function fetch( string $url ): string {
		for ( $redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++ ) {
			$this->guard->assertSafe( $url );

			$body = '';
			$tooBig = false;
			$limit = (int)$this->options->get( ConfigNames::RemoteMaxResponseSize );

			$request = $this->httpRequestFactory->create( $url, $this->getRequestOptions(), __METHOD__ );
			$request->setCallback(
				/** @param mixed $resource @phan-unused-param */
				static function ( mixed $resource, string $chunk ) use ( &$body, &$tooBig, $limit ): int {
					$body .= $chunk;
					if ( strlen( $body ) > $limit ) {
						$tooBig = true;
						return 0;
					}

					return strlen( $chunk );
				}
			);

			$status = $request->execute();
			if ( $tooBig ) {
				throw new RemoteWikiException( PreflightProblemKind::BadResponse, "The answer of $url is too big" );
			}

			$code = $request->getStatus();
			if ( $code === 429 ) {
				throw new RemoteWikiException( PreflightProblemKind::RateLimited, "$url answered with 429" );
			}

			if ( in_array( $code, self::REDIRECT_STATUSES, true ) ) {
				$location = $request->getResponseHeader( 'location' );
				$next = is_string( $location ) ? RemoteUrl::resolve( $url, $location ) : null;
				if ( $next === null ) {
					throw new RemoteWikiException( PreflightProblemKind::BadResponse, "$url redirects nowhere" );
				}

				$url = $next;
				continue;
			}

			if ( !$status->isOK() || $code < 200 || $code >= 300 ) {
				throw new RemoteWikiException( PreflightProblemKind::Unreachable, "$url answered with $code" );
			}

			return $body;
		}

		throw new RemoteWikiException( PreflightProblemKind::BadResponse, 'Too many redirects' );
	}

	/** @return array<string, mixed> */
	private function getRequestOptions(): array {
		$timeout = (int)$this->options->get( ConfigNames::RemoteTimeout );
		$options = [
			'timeout' => $timeout,
			'connectTimeout' => $timeout,
			'followRedirects' => false,
		];

		$userAgent = (string)$this->options->get( ConfigNames::RemoteUserAgent );
		if ( $userAgent !== '' ) {
			$options['userAgent'] = $userAgent;
		}

		return $options;
	}
}
