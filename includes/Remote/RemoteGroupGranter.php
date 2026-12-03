<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Config\Config;
use MediaWiki\Config\ServiceOptions;
use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\MainConfigNames;
use MediaWiki\Message\Message;
use MediaWiki\Permissions\GroupPermissionsLookup;
use MediaWiki\User\User;
use MediaWiki\User\UserGroupManager;
use Miraheze\RequestImport\ConfigNames;
use Miraheze\RequestImport\Hooks\HookRunner;
use function array_diff;
use function array_filter;
use function array_intersect;
use function array_map;
use function array_merge;
use function array_unique;
use function array_values;
use function implode;
use function in_array;
use function is_array;
use function is_string;
use function parse_url;
use function strval;
use const PHP_URL_HOST;

/**
 * Gives the accounts of imported users the groups that they had on the imported wiki, but only the groups that
 * the wiki that is imported into has said to give, and never one that could be used to take over the wiki.
 */
class RemoteGroupGranter {

	public const array CONSTRUCTOR_OPTIONS = [
		ConfigNames::Groups,
		ConfigNames::GroupsMode,
		ConfigNames::PrivilegedGroups,
		ConfigNames::RestrictedRights,
	];

	public const string MODE_NONE = 'none';
	public const string MODE_CLAIM = 'claim';
	public const string MODE_IMPORT = 'import';

	/**
	 * A group with one of these rights is never given, and no setting can change that, as it could be used to
	 * give itself more or to run code on the wiki.
	 */
	public const array FORBIDDEN_RIGHTS = [
		'editinterface',
		'editsitecss',
		'editsitejs',
		'editsitejson',
		'gadgets-definition-edit',
		'gadgets-edit',
		'managewiki-permissions',
		'userrights',
	];

	/** A group with entries in one of these settings can change which groups users have, so it is never given. */
	private const array GROUP_CHANGE_SETTINGS = [
		MainConfigNames::AddGroups,
		MainConfigNames::GroupsAddToSelf,
		MainConfigNames::RemoveGroups,
	];

	public function __construct(
		private readonly Config $mainConfig,
		private readonly GroupPermissionsLookup $groupPermissionsLookup,
		private readonly HookRunner $hookRunner,
		private readonly ServiceOptions $options,
		private readonly UserGroupManager $userGroupManager,
	) {
		$options->assertRequiredOptions( self::CONSTRUCTOR_OPTIONS );
	}

	/** @return string One of the MODE constants, which is none for any other setting. */
	public function getMode(): string {
		$mode = $this->options->get( ConfigNames::GroupsMode );
		return in_array( $mode, [ self::MODE_CLAIM, self::MODE_IMPORT ], true ) ? $mode : self::MODE_NONE;
	}

	/**
	 * @param list<string> $groups Groups of the imported wiki.
	 * @return list<string> Those that can be given here.
	 */
	public function filter( array $groups ): array {
		$allowed = $this->options->get( ConfigNames::Groups );
		if ( !$allowed || $this->getMode() === self::MODE_NONE ) {
			return [];
		}

		$groups = array_values( array_intersect(
			array_unique( $groups ),
			array_map( strval( ... ), (array)$allowed ),
			$this->userGroupManager->listAllGroups()
		) );

		$groups = array_values( array_diff( $groups, $this->userGroupManager->listAllImplicitGroups() ) );

		return array_values( array_filter( $groups, $this->isGrantable( ... ) ) );
	}

	private function isGrantable( string $group ): bool {
		$rights = $this->groupPermissionsLookup->getGroupPermissions( [ $group ] );
		if ( array_intersect( $rights, self::FORBIDDEN_RIGHTS ) ) {
			return false;
		}

		foreach ( self::GROUP_CHANGE_SETTINGS as $setting ) {
			if ( $this->changesGroups( $setting, $group ) ) {
				return false;
			}
		}

		// These are the groups and rights that ManageWiki does not manage, if it is installed.
		if ( in_array( $group, $this->getList( 'ManageWikiPermissionsDisallowedGroups' ), true ) ||
			array_intersect( $rights, $this->getList( 'ManageWikiPermissionsDisallowedRights' ) )
		) {
			return false;
		}

		$restricted = array_map( strval( ... ), (array)$this->options->get( ConfigNames::RestrictedRights ) );
		$privileged = (array)$this->options->get( ConfigNames::PrivilegedGroups );
		if ( array_intersect( $rights, $restricted ) &&
			( $this->getMode() !== self::MODE_CLAIM || !in_array( $group, $privileged, true ) )
		) {
			return false;
		}

		$grantable = true;
		$this->hookRunner->onRequestImportGroupGrantable( $group, $grantable );
		return $grantable;
	}

	/** Whether a group has entries in a setting of which groups it can give or take. */
	private function changesGroups( string $setting, string $group ): bool {
		$value = $this->mainConfig->has( $setting ) ? $this->mainConfig->get( $setting ) : [];
		return is_array( $value ) && !empty( $value[$group] );
	}

	/** @return list<string> */
	private function getList( string $name ): array {
		$value = $this->mainConfig->has( $name ) ? $this->mainConfig->get( $name ) : [];
		return is_array( $value ) ? array_values( array_map( strval( ... ), $value ) ) : [];
	}

	/** The name of the user that gives the groups, which is the one that core reserves from the same message. */
	public static function getActorName(): string {
		return Message::newFromKey( 'requestimport-claim-actor' )->inContentLanguage()->text();
	}

	/**
	 * The user that the groups are given by, which is made if it does not exist.
	 *
	 * @return ?User Null if a user that is not a system user has the name, or the name is not one that can be made.
	 */
	public function getActor(): ?User {
		$name = self::getActorName();
		return $name !== '' ? User::newSystemUser( $name, [ 'steal' => false ] ) : null;
	}

	/**
	 * Gives the groups that can be given, and writes each to the rights log with the wiki that it is from.
	 *
	 * @param User $user
	 * @param list<string> $groups Groups of the imported wiki.
	 * @param string $apiUrl The address of the API of the imported wiki.
	 * @return list<string> The groups that were given.
	 */
	public function grant( User $user, array $groups, string $apiUrl ): array {
		$actor = $this->getActor();
		$groups = array_diff( $this->filter( $groups ), $this->userGroupManager->getUserGroups( $user ) );
		if ( $actor === null || !$groups ) {
			return [];
		}

		$before = $this->userGroupManager->getUserGroups( $user );
		$given = [];
		foreach ( $groups as $group ) {
			if ( $this->userGroupManager->addUserToGroup( $user, $group ) ) {
				$given[] = $group;
			}
		}

		if ( !$given ) {
			return [];
		}

		$host = parse_url( $apiUrl, PHP_URL_HOST );
		$entry = new ManualLogEntry( 'rights', 'rights' );
		$entry->setPerformer( $actor );
		$entry->setTarget( $user->getUserPage() );
		$entry->setComment( Message::newFromKey(
			'requestimport-rights-reason',
			is_string( $host ) ? $host : $apiUrl,
			implode( ', ', $given )
		)->inContentLanguage()->text() );
		$entry->setParameters( [
			'4::oldgroups' => $before,
			'5::newgroups' => array_values( array_merge( $before, $given ) ),
			'oldmetadata' => array_map(
				static fn ( string $group ): array => [ 'group' => $group, 'expiry' => null ],
				$before
			),
			'newmetadata' => array_map(
				static fn ( string $group ): array => [ 'group' => $group, 'expiry' => null ],
				array_merge( $before, $given )
			),
		] );
		$entry->publish( $entry->insert() );

		return $given;
	}
}
