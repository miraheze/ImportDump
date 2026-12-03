<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Hooks\Handlers;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;
use Miraheze\RequestImport\Maintenance\MigrateEchoTypes;
use Miraheze\RequestImport\Maintenance\MigrateLogParams;
use Miraheze\RequestImport\Maintenance\MigrateLogTypes;
use Miraheze\RequestImport\Request\RequestManager;

class Installer implements LoadExtensionSchemaUpdatesHook {

	/** @inheritDoc */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$dbType = $updater->getDB()->getType();
		$dir = __DIR__ . '/../../../sql';

		$updater->addExtensionUpdateOnVirtualDomain( [
			RequestManager::VIRTUAL_DOMAIN,
			'addTable',
			'import_requests',
			"$dir/$dbType/tables-generated.sql",
			true,
		] );

		$updater->addExtensionUpdateOnVirtualDomain( [
			RequestManager::VIRTUAL_DOMAIN,
			'addTable',
			'import_request_remote',
			"$dir/$dbType/patch-import_request_remote.sql",
			true,
		] );

		$updater->addExtensionUpdateOnVirtualDomain( [
			RequestManager::VIRTUAL_DOMAIN,
			'addField',
			'import_request_remote',
			'remote_rights',
			"$dir/$dbType/patch-import_request_remote-remote_rights.sql",
			true,
		] );

		$updater->addExtensionUpdateOnVirtualDomain( [
			RequestManager::VIRTUAL_DOMAIN,
			'addTable',
			'import_remote_map',
			"$dir/$dbType/patch-import_remote_map.sql",
			true,
		] );

		$updater->addExtensionUpdateOnVirtualDomain( [
			RequestManager::VIRTUAL_DOMAIN,
			'addTable',
			'import_remote_sync',
			"$dir/$dbType/patch-import_remote_sync.sql",
			true,
		] );

		$updater->addExtensionUpdateOnVirtualDomain( [
			RequestManager::VIRTUAL_DOMAIN,
			'addTable',
			'import_request_credentials',
			"$dir/$dbType/patch-import_request_credentials.sql",
			true,
		] );

		// The other databases keep the type as text, so only MySQL has to be told about the new one.
		if ( $dbType === 'mysql' ) {
			$updater->addExtensionUpdateOnVirtualDomain( [
				RequestManager::VIRTUAL_DOMAIN,
				'modifyField',
				'import_requests',
				'request_type',
				"$dir/mysql/patch-request_type-remote.sql",
				true,
			] );
		}

		$updater->addPostDatabaseUpdateMaintenance( MigrateLogParams::class );
		$updater->addPostDatabaseUpdateMaintenance( MigrateLogTypes::class );
		$updater->addPostDatabaseUpdateMaintenance( MigrateEchoTypes::class );
	}
}
