<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Hooks;

use MediaWiki\HookContainer\HookContainer;
use Miraheze\RequestImport\Request\RequestManager;
use Miraheze\RequestImport\Request\RequestStatus;

class HookRunner implements
	RequestImportCreateNamespacesHook,
	RequestImportGetTargetStateHook,
	RequestImportGroupGrantableHook,
	RequestImportImagesGetFilesHook,
	RequestImportStatusUpdateHook,
	RequestImportXmlGetFileHook
{

	public function __construct(
		private readonly HookContainer $container,
	) {
	}

	/** @inheritDoc */
	public function onRequestImportCreateNamespaces(
		string $target,
		array $namespaces,
		array &$created
	): void {
		$this->container->run(
			'RequestImportCreateNamespaces',
			[ $target, $namespaces, &$created ],
			[ 'abortable' => false ]
		);
	}

	/** @inheritDoc */
	public function onRequestImportGetTargetState(
		string $target,
		array $requesterGroups,
		?array &$extensions,
		array &$settings,
		array &$rights
	): void {
		$this->container->run(
			'RequestImportGetTargetState',
			[ $target, $requesterGroups, &$extensions, &$settings, &$rights ],
			[ 'abortable' => false ]
		);
	}

	/** @inheritDoc */
	public function onRequestImportGroupGrantable( string $group, bool &$grantable ): void {
		$this->container->run(
			'RequestImportGroupGrantable',
			[ $group, &$grantable ],
			[ 'abortable' => false ]
		);
	}

	/** @inheritDoc */
	public function onRequestImportImagesGetFiles(
		string $directory,
		RequestManager $requestManager,
		int $offset,
		int $limit
	): void {
		$this->container->run(
			'RequestImportImagesGetFiles',
			[ $directory, $requestManager, $offset, $limit ],
			[ 'abortable' => false ]
		);
	}

	/** @inheritDoc */
	public function onRequestImportStatusUpdate(
		RequestManager $requestManager,
		RequestStatus $newStatus,
		RequestStatus $oldStatus
	): void {
		$this->container->run(
			'RequestImportStatusUpdate',
			[ $requestManager, $newStatus, $oldStatus ],
			[ 'abortable' => false ]
		);
	}

	/** @inheritDoc */
	public function onRequestImportXmlGetFile(
		string &$filePath,
		RequestManager $requestManager
	): void {
		$this->container->run(
			'RequestImportXmlGetFile',
			[ &$filePath, $requestManager ],
			[ 'abortable' => false ]
		);
	}
}
