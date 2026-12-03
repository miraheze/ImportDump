<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Config\ServiceOptions;
use MediaWiki\MainConfigNames;
use MediaWiki\Title\Title;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function strval;
use const NS_MEDIAWIKI;

/** Tells which rights are needed to edit a title here, for the pages that are only for those who have them. */
class RemotePageRights {

	public const array CONSTRUCTOR_OPTIONS = [
		MainConfigNames::NamespaceProtection,
	];

	public function __construct(
		private readonly ServiceOptions $options,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/**
	 * Interface messages and the scripts and styles of the site or of users need their own rights, as does a
	 * namespace that is protected, such as the one for gadgets.
	 *
	 * @return list<string>
	 */
	public function getRequiredRights( Title $title ): array {
		$rights = $this->getNamespaceRights( $title->getNamespace() );
		if ( $title->getNamespace() === NS_MEDIAWIKI ) {
			$rights[] = 'editinterface';
		}

		if ( $title->isSiteJsConfigPage() ) {
			$rights[] = 'editsitejs';
		}

		if ( $title->isSiteCssConfigPage() ) {
			$rights[] = 'editsitecss';
		}

		if ( $title->isSiteJsonConfigPage() ) {
			$rights[] = 'editsitejson';
		}

		if ( $title->isUserJsConfigPage() ) {
			$rights[] = 'edituserjs';
		}

		if ( $title->isUserCssConfigPage() ) {
			$rights[] = 'editusercss';
		}

		if ( $title->isUserJsonConfigPage() ) {
			$rights[] = 'edituserjson';
		}

		return array_values( array_unique( $rights ) );
	}

	/** @return array<int, list<string>> The rights that the namespaces that are protected need, by namespace. */
	public function getProtectedNamespaces(): array {
		$protected = [];
		foreach ( array_keys( (array)$this->options->get( MainConfigNames::NamespaceProtection ) ) as $namespace ) {
			$rights = $this->getNamespaceRights( (int)$namespace );
			if ( $rights ) {
				$protected[(int)$namespace] = $rights;
			}
		}

		return $protected;
	}

	/** @return list<string> */
	private function getNamespaceRights( int $namespace ): array {
		$protection = $this->options->get( MainConfigNames::NamespaceProtection )[$namespace] ?? [];
		return array_values( array_map( strval( ... ), (array)$protection ) );
	}
}
