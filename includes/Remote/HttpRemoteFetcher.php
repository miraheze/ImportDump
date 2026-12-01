<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Http\HttpRequestFactory;
use Miraheze\RequestImport\ConfigNames;
use SensitiveParameter;
use Wikimedia\CookieJar;
use function ctype_digit;
use function fclose;
use function fopen;
use function fwrite;
use function in_array;
use function is_string;
use function str_starts_with;
use function strlen;
use function strtolower;
use function trim;

class HttpRemoteFetcher implements RemoteFetcher {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::RemoteMaxResponseSize,
		ConfigNames::RemoteTimeout,
		ConfigNames::RemoteUserAgent,
	];

	private const int MAX_REDIRECTS = 3;

	private const array REDIRECT_STATUSES = [ 301, 302, 303, 307, 308 ];

	/** The statuses of a wiki that has no answer for now. 0 is no answer at all, such as a timeout. */
	private const array TRANSIENT_STATUSES = [ 0, 408, 500, 502, 503, 504 ];

	public function __construct(
		private readonly HttpRequestFactory $httpRequestFactory,
		private readonly RemoteUrlGuard $guard,
		private readonly ServiceOptions $options,
		private readonly bool $keepsCookies,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/** The cookies of this session, which are only kept if it is one. */
	private ?CookieJar $cookieJar = null;

	/** @inheritDoc */
	public function fetch( string $url ): string {
		return $this->request( $url, null, null, (int)$this->options->get( ConfigNames::RemoteMaxResponseSize ), null );
	}

	/** @inheritDoc */
	public function download( string $url, string $path, int $maxBytes, ?string $accept ): void {
		$this->request( $url, null, $path, $maxBytes, $accept );
	}

	/** @inheritDoc */
	public function post( string $url, #[SensitiveParameter] array $fields ): string {
		if ( !str_starts_with( strtolower( $url ), 'https://' ) ) {
			throw new RemoteWikiException( PreflightProblemKind::LoginInsecure, "$url does not use https" );
		}

		return $this->request(
			$url,
			$fields,
			null,
			(int)$this->options->get( ConfigNames::RemoteMaxResponseSize ),
			null
		);
	}

	/** @inheritDoc */
	public function newSession(): self {
		return new self( $this->httpRequestFactory, $this->guard, $this->options, true );
	}

	/**
	 * @param string $url
	 * @param ?array<string, string|int> $fields What to send, or null to only read the address.
	 * @param ?string $path Where to save the answer, or null to give it back.
	 * @param int $limit The most bytes of the answer.
	 * @param ?string $accept What to say that the answer is wanted as, or null to not say.
	 */
	private function request(
		string $url,
		#[SensitiveParameter] ?array $fields,
		?string $path,
		int $limit,
		?string $accept
	): string {
		for ( $redirects = 0; $redirects <= self::MAX_REDIRECTS; $redirects++ ) {
			$this->guard->assertSafe( $url );

			$body = '';
			$size = 0;
			$tooBig = false;
			$handle = $path === null ? null : fopen( $path, 'wb' );
			if ( $path !== null && $handle === false ) {
				throw new RemoteWikiException( PreflightProblemKind::Unreachable, "$path cannot be written" );
			}

			$request = $this->httpRequestFactory->create( $url, $this->getRequestOptions( $fields ), __METHOD__ );
			if ( $accept !== null ) {
				$request->setHeader( 'Accept', $accept );
			}

			if ( $this->cookieJar !== null ) {
				$request->setCookieJar( $this->cookieJar );
			}

			$request->setCallback(
				/** @param mixed $resource @phan-unused-param */
				static function (
					mixed $resource,
					string $chunk
				) use ( &$body, &$size, &$tooBig, $handle, $limit ): int {
					$size += strlen( $chunk );
					if ( $size > $limit ) {
						$tooBig = true;
						return 0;
					}

					if ( $handle ) {
						return (int)fwrite( $handle, $chunk );
					}

					$body .= $chunk;
					return strlen( $chunk );
				}
			);

			$status = $request->execute();
			if ( $handle ) {
				fclose( $handle );
			}

			if ( $this->keepsCookies ) {
				$this->cookieJar = $request->getCookieJar();
			}

			if ( $tooBig ) {
				throw new RemoteWikiException( PreflightProblemKind::BadResponse, "The answer of $url is too big" );
			}

			$code = $request->getStatus();
			if ( $code === 429 ) {
				throw new RemoteWikiException(
					PreflightProblemKind::RateLimited,
					"$url answered with 429",
					transient: true,
					retryAfter: $this->getRetryAfter( $request->getResponseHeader( 'retry-after' ) )
				);
			}

			if ( in_array( $code, self::REDIRECT_STATUSES, true ) ) {
				if ( $fields !== null ) {
					throw new RemoteWikiException( PreflightProblemKind::BadResponse, "$url redirected a post" );
				}

				$location = $request->getResponseHeader( 'location' );
				$next = is_string( $location ) ? RemoteUrl::resolve( $url, $location ) : null;
				if ( $next === null ) {
					throw new RemoteWikiException( PreflightProblemKind::BadResponse, "$url redirects nowhere" );
				}

				$url = $next;
				continue;
			}

			if ( !$status->isOK() || $code < 200 || $code >= 300 ) {
				$retryAfter = $this->getRetryAfter( $request->getResponseHeader( 'retry-after' ) );
				throw new RemoteWikiException(
					PreflightProblemKind::Unreachable,
					"$url answered with $code",
					transient: in_array( $code, self::TRANSIENT_STATUSES, true ),
					retryAfter: $code === 503 ? $retryAfter : null
				);
			}

			return $body;
		}

		throw new RemoteWikiException( PreflightProblemKind::BadResponse, 'Too many redirects' );
	}

	/** @return ?int The seconds that a wiki asked to wait, if it gave them as a number. */
	private function getRetryAfter( mixed $header ): ?int {
		return is_string( $header ) && ctype_digit( trim( $header ) ) ? (int)trim( $header ) : null;
	}

	/**
	 * @param ?array<string, string|int> $fields
	 * @return array<string, mixed>
	 */
	private function getRequestOptions( #[SensitiveParameter] ?array $fields ): array {
		$timeout = (int)$this->options->get( ConfigNames::RemoteTimeout );
		$options = [
			'timeout' => $timeout,
			'connectTimeout' => $timeout,
			'followRedirects' => false,
		];

		if ( $fields !== null ) {
			$options['method'] = 'POST';
			$options['postData'] = $fields;
		}

		$userAgent = (string)$this->options->get( ConfigNames::RemoteUserAgent );
		if ( $userAgent !== '' ) {
			$options['userAgent'] = $userAgent;
		}

		return $options;
	}
}
