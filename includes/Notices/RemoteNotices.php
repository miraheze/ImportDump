<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Notices;

use MediaWiki\Context\IContextSource;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;
use Miraheze\RequestImport\Request\RequestType;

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
		if ( $requestManager->getType() !== RequestType::Remote ) {
			return [];
		}

		return [ new RequestNotice(
			severity: NoticeSeverity::Warning,
			html: $context->msg( 'requestimport-info-remote-not-ready' )->escaped(),
			invalidates: true,
			declines: false,
			pinned: false,
		) ];
	}
}
