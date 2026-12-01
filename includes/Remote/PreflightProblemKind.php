<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

enum PreflightProblemKind: string {

	/** No MediaWiki API could be found at the address. */
	case ApiNotFound = 'api-not-found';

	/** The wiki sent something that is not an answer of the API. */
	case BadResponse = 'bad-response';

	/** The target wiki does not exist, or the requester has no account there. */
	case InvalidTarget = 'invalid-target';

	/** The address is not a web address that can be read. */
	case InvalidUrl = 'invalid-url';

	/** The wiki does not say under which license its content is. */
	case LicenseMissing = 'license-missing';

	/** The wiki has a license that cannot be imported into the license of the target wiki. */
	case LicenseNotAllowed = 'license-not-allowed';

	/** The login was refused by the wiki. */
	case LoginFailed = 'login-failed';

	/** The login would have been sent to a wiki that does not use https. */
	case LoginInsecure = 'login-insecure';

	/** The login is not allowed to read what was asked for, such as deleted pages. */
	case PermissionDenied = 'permission-denied';

	/** The wiki needs a login to be read. */
	case PrivateWiki = 'private-wiki';

	/** The wiki told us to slow down. */
	case RateLimited = 'rate-limited';

	/** The target wiki does not report its license, so the license of the wiki cannot be compared. */
	case TargetLicenseUnknown = 'target-license-unknown';

	/** The wiki has more files than can be imported. */
	case TooManyFiles = 'too-many-files';

	/** The wiki has more pages than can be imported. */
	case TooManyPages = 'too-many-pages';

	/** The wiki has more revisions than can be imported. */
	case TooManyRevisions = 'too-many-revisions';

	/** The wiki could not be reached. */
	case Unreachable = 'unreachable';

	/** The address does not lead to a public website, which is never fetched. */
	case UnsafeHost = 'unsafe-host';

	/**
	 * The message key that explains this kind of problem.
	 *
	 * Messages that can be used here:
	 * * requestimport-preflight-api-not-found
	 * * requestimport-preflight-bad-response
	 * * requestimport-preflight-invalid-target
	 * * requestimport-preflight-invalid-url
	 * * requestimport-preflight-license-missing
	 * * requestimport-preflight-license-not-allowed
	 * * requestimport-preflight-login-failed
	 * * requestimport-preflight-login-insecure
	 * * requestimport-preflight-permission-denied
	 * * requestimport-preflight-private-wiki
	 * * requestimport-preflight-rate-limited
	 * * requestimport-preflight-target-license-unknown
	 * * requestimport-preflight-too-many-files
	 * * requestimport-preflight-too-many-pages
	 * * requestimport-preflight-too-many-revisions
	 * * requestimport-preflight-unreachable
	 * * requestimport-preflight-unsafe-host
	 */
	public function getMessageKey(): string {
		return 'requestimport-preflight-' . $this->value;
	}
}
