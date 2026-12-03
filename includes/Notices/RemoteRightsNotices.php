<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Notices;

use MediaWiki\Context\IContextSource;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use function array_keys;
use function array_merge;
use function array_slice;
use function array_unique;
use function array_values;
use function count;

/** Tells the requester which rights they need before an import, as the pages that need them are left out without. */
final class RemoteRightsNotices implements NoticeProvider {

	/** How many of the pages that need the rights are named. */
	private const int EXAMPLES = 5;

	/** @inheritDoc */
	public function getAudience(): NoticeAudience {
		return NoticeAudience::Parties;
	}

	/** @inheritDoc */
	public function isAlwaysAtTop(): false {
		return false;
	}

	/** @inheritDoc */
	public function requiresTargetAccess(): true {
		return true;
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
		$missing = $requestManager->getMissingRemoteRights();
		if ( !$missing ) {
			return [];
		}

		$rights = array_keys( $missing );
		$pages = array_slice(
			array_values( array_unique( array_merge( ...array_values( $missing ) ) ) ),
			0,
			self::EXAMPLES
		);

		return [ new RequestNotice(
			severity: NoticeSeverity::Warning,
			html: $context->msg( 'requestimport-info-remote-missing-rights',
				$requestManager->getRequester()->getName(),
				$requestManager->getTarget(),
				$context->getLanguage()->commaList( $rights ),
				count( $rights ),
				$context->getLanguage()->commaList( $pages ),
				count( $pages )
			)->escaped(),
			invalidates: false,
			declines: false,
			pinned: false,
		) ];
	}
}
