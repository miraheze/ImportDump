<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\NamespaceInfo;
use MediaWiki\Title\Title;
use MediaWiki\Title\TitleFactory;
use function str_starts_with;
use function strlen;
use function substr;
use const NS_MAIN;

/** Finds the title on the wiki that is imported into for a title of the wiki that is imported. */
class RemoteTitleMapper {

	public function __construct(
		private readonly NamespaceInfo $namespaceInfo,
		private readonly TitleFactory $titleFactory,
	) {
	}

	/**
	 * A namespace that this wiki does not have keeps its name as the start of the title, in the main
	 * namespace, so that the page is still there.
	 *
	 * @param int $namespace
	 * @param string $title
	 * @param array<int, array{name: string, canonical: string, content: bool}> $remoteNamespaces
	 */
	public function map( int $namespace, string $title, array $remoteNamespaces ): ?Title {
		if ( !$this->namespaceInfo->exists( $namespace ) ) {
			return $this->titleFactory->makeTitleSafe( NS_MAIN, $title );
		}

		$name = $remoteNamespaces[$namespace]['name'] ?? '';
		if ( $name !== '' && str_starts_with( $title, $name . ':' ) ) {
			$title = substr( $title, strlen( $name ) + 1 );
		}

		return $this->titleFactory->makeTitleSafe( $namespace, $title );
	}
}
