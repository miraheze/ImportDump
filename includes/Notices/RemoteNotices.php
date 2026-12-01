<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Notices;

use MediaWiki\Context\IContextSource;
use Miraheze\RequestImport\Remote\RemoteImporter;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use function array_diff;
use function array_map;
use function array_values;

final class RemoteNotices implements NoticeProvider {

	/** @inheritDoc */
	public function getAudience(): NoticeAudience {
		return NoticeAudience::Handlers;
	}

	/** @inheritDoc */
	public function isAlwaysAtTop(): false {
		return false;
	}

	/** @inheritDoc */
	public function requiresTargetAccess(): false {
		return false;
	}

	/**
	 * @inheritDoc
	 * @param RequestStatus $status @phan-unused-param
	 */
	public function getNotices(
		RequestManager $requestManager,
		IContextSource $context,
		RequestStatus $status
	): array {
		$remote = $requestManager->getRemoteRequest();
		if ( $remote === null ) {
			return [];
		}

		$notices = [];

		$unsupported = array_values( array_diff( $remote->options->getEnabled(), RemoteImporter::SUPPORTED_OPTIONS ) );
		if ( $unsupported ) {
			// Messages that can be used here:
			// * requestimport-label-remote-option-abusefilters
			// * requestimport-label-remote-option-deleted
			// * requestimport-label-remote-option-interwiki
			// * requestimport-label-remote-option-logs
			// * requestimport-label-remote-option-protections
			$labels = array_map(
				static fn ( string $name ): string => $context
					->msg( "requestimport-label-remote-option-$name" )
					->text(),
				$unsupported
			);

			$notices[] = new RequestNotice(
				severity: NoticeSeverity::Warning,
				html: $context->msg( 'requestimport-info-remote-options-not-ready' )
					->plaintextParams( $context->getLanguage()->commaList( $labels ) )
					->escaped(),
				invalidates: true,
				declines: false,
				pinned: false,
			);
		}

		if ( $remote->files > 0 ) {
			$notices[] = new RequestNotice(
				severity: NoticeSeverity::Notice,
				html: $context->msg( 'requestimport-info-remote-files-not-imported' )
					->numParams( $remote->files )
					->escaped(),
				invalidates: false,
				declines: false,
				pinned: false,
			);
		}

		return $notices;
	}
}
