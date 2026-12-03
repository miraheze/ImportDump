<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MainConfigNames;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Requirements\TargetStateProvider;
use function in_array;
use function preg_match;
use function preg_replace;
use function rtrim;
use function str_starts_with;
use function strtolower;
use function trim;

class PreflightChecker {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::LicenseCompatibility,
		ConfigNames::RemoteMaxFiles,
		ConfigNames::RemoteMaxPages,
		ConfigNames::RemoteMaxRevisions,
		MainConfigNames::LocalDatabases,
	];

	public function __construct(
		private readonly RemoteRightsChecker $rightsChecker,
		private readonly RemoteWikiClient $client,
		private readonly ServiceOptions $options,
		private readonly TargetStateProvider $targetStateProvider,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * Checks whether the wiki at an address can be imported into a wiki, without importing anything.
	 * The requester needs an account on the target wiki.
	 *
	 * @param string $url
	 * @param string $target
	 * @param string $userName
	 * @param ?RemoteCredentials $credentials The login to read the wiki with, or null to read it without.
	 */
	public function check(
		string $url,
		string $target,
		string $userName,
		?RemoteCredentials $credentials
	): PreflightResult {
		$targetExists = in_array( $target, $this->options->get( MainConfigNames::LocalDatabases ), true );
		if ( !$targetExists || $this->targetStateProvider->getGroups( $target, $userName ) === null ) {
			return new PreflightResult( null, [ new PreflightProblem( PreflightProblemKind::InvalidTarget, [] ) ], [] );
		}

		try {
			$info = $this->client->connect( trim( $url ), $credentials );
		} catch ( RemoteWikiException $e ) {
			// The requester only gets what kind of problem it was, so what went wrong is kept for the wiki.
			LoggerFactory::getInstance( 'RequestImport' )->warning(
				'The wiki at {url} could not be checked: {reason}',
				[ 'url' => $url, 'kind' => $e->kind->value, 'reason' => $e->getMessage() ]
			);

			return new PreflightResult( null, [ new PreflightProblem( $e->kind, [] ) ], [] );
		}

		$problems = [];
		$limits = [
			[ PreflightProblemKind::TooManyPages, $info->pages, ConfigNames::RemoteMaxPages ],
			[ PreflightProblemKind::TooManyRevisions, $info->revisions, ConfigNames::RemoteMaxRevisions ],
			[ PreflightProblemKind::TooManyFiles, $info->files, ConfigNames::RemoteMaxFiles ],
		];

		foreach ( $limits as [ $kind, $count, $option ] ) {
			$limit = (int)$this->options->get( $option );
			if ( $count > $limit ) {
				$problems[] = new PreflightProblem( $kind, [ $count, $limit ] );
			}
		}

		$targetLicense = $this->targetStateProvider->getState( $target, $userName )->getLicense();
		$license = $this->checkLicense( $info, $targetLicense );
		if ( $license !== null ) {
			$problems[] = $license;
		}

		// Nothing is imported if there is a problem, so the pages are only read when there is none.
		$rights = $problems === [] ? $this->rightsChecker->find( $info, $credentials ) : [];

		return new PreflightResult( $info, $problems, $rights );
	}

	private function checkLicense( RemoteWikiInfo $info, ?string $targetLicense ): ?PreflightProblem {
		if ( $info->rightsUrl === '' && $info->rightsText === '' ) {
			return new PreflightProblem( PreflightProblemKind::LicenseMissing, [] );
		}

		if ( $targetLicense === null ) {
			return new PreflightProblem( PreflightProblemKind::TargetLicenseUnknown, [] );
		}

		if ( !$this->isCompatible( $info->rightsUrl, $targetLicense ) &&
			!$this->isCompatible( $this->getAddressFromName( $info->rightsText ), $targetLicense )
		) {
			return new PreflightProblem(
				PreflightProblemKind::LicenseNotAllowed,
				[ $info->rightsUrl !== '' ? $info->rightsUrl : $info->rightsText, $targetLicense ]
			);
		}

		return null;
	}

	/** Whether content under the license at $source can be put under the license at $target. */
	private function isCompatible( string $source, string $target ): bool {
		$source = $this->normalizeLicenseUrl( $source );
		$target = $this->normalizeLicenseUrl( $target );
		if ( $source === '' || $target === '' ) {
			return false;
		}

		if ( $this->startsWithAddress( $source, $target ) ) {
			return true;
		}

		foreach ( $this->options->get( ConfigNames::LicenseCompatibility ) as $license => $sources ) {
			if ( !$this->startsWithAddress( $target, $this->normalizeLicenseUrl( (string)$license ) ) ) {
				continue;
			}

			foreach ( $sources as $allowed ) {
				$allowed = $this->normalizeLicenseUrl( $allowed );
				if ( $allowed !== '' && $this->startsWithAddress( $source, $allowed ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Some wikis link to their own page about the license, so the name is used then. The name can be short, as
	 * in CC BY-SA 4.0, or the full one, as in Creative Commons Attribution-ShareAlike 4.0 International.
	 * A name without a version is taken to be version 3.0, as that is what those wikis use.
	 */
	private function getAddressFromName( string $name ): string {
		$name = strtolower( trim( $name ) );

		// Any license that limits more than attribution and share alike is not one that can be matched by name.
		if ( preg_match( '/(?:^|[\s(-])(?:nc|nd)(?:[\s)-]|$)|non-?commercial|no-?deriv/', $name ) ) {
			return '';
		}

		$long = '/\bcreative commons attribution(?:[ -]?(share-?alike))?(?![a-z])/';
		if ( preg_match( '/\bcc[ -]by(-sa)?(?![a-z])/', $name, $matches ) ) {
			$shareAlike = ( $matches[1] ?? '' ) !== '';
		} elseif ( preg_match( $long, $name, $matches ) ) {
			$shareAlike = ( $matches[1] ?? '' ) !== '';
		} else {
			return '';
		}

		preg_match( '/\b(\d\.\d)\b/', $name, $version );

		return 'https://creativecommons.org/licenses/by' . ( $shareAlike ? '-sa' : '' ) . '/' .
			( $version[1] ?? '3.0' ) . '/';
	}

	/** Whether an address is the prefix itself or continues it, so that by-sa/4.0 does not match by-sa/4.01. */
	private function startsWithAddress( string $address, string $prefix ): bool {
		return $address === $prefix || str_starts_with( $address, $prefix . '/' );
	}

	/** Leaves out the scheme, a leading www and trailing slashes, so that the way a link is written does not matter. */
	private function normalizeLicenseUrl( string $url ): string {
		return rtrim( (string)preg_replace( '#^(?:https?:)?//(?:www\.)?#', '', strtolower( trim( $url ) ) ), '/' );
	}
}
