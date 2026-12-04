<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Block\DatabaseBlockStore;
use MediaWiki\Block\Restriction\ActionRestriction;
use MediaWiki\Block\Restriction\NamespaceRestriction;
use MediaWiki\Block\Restriction\PageRestriction;
use MediaWiki\User\ActorStore;
use MediaWiki\User\ExternalUserNames;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserIdentityValue;
use MediaWiki\User\UserRigorOptions;
use Miraheze\RequestImport\Claim\StubAccounts;
use Wikimedia\IPUtils;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IExpression;
use Wikimedia\Rdbms\LikeValue;
use Wikimedia\Timestamp\TimestampFormat;
use function array_chunk;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function max;
use function str_ends_with;
use function strlen;
use function substr;
use function wfTimestamp;
use function wfTimestampNow;

/**
 * Makes an account on this wiki for each user that did something on the imported wiki, so that what they did is
 * theirs when they take the account over, and copies the blocks. The users are those that the imported pages, logs and
 * files are credited to, as what is done with the accounts of a wiki that is moved is to make one for every name that
 * has done something.
 */
class RemoteUserImporter {

	/** What a name gets after it when a user here has it, as the grabbers do. */
	public const string CONFLICT_SUFFIX = '@conflict';

	/** How many names are handled at once. */
	private const int BATCH_SIZE = 500;

	/** The numbers that the actions of a partial block have. */
	private const array ACTIONS = [
		'upload' => 1,
		'move' => 2,
		'create' => 3,
	];

	public function __construct(
		private readonly ActorStore $actorStore,
		private readonly DatabaseBlockStore $blockStore,
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteGroupGranter $groupGranter,
		private readonly RemoteIdMap $idMap,
		private readonly RemoteUserReader $reader,
		private readonly StubAccounts $stubAccounts,
		private readonly RemoteTitleMapper $titleMapper,
		private readonly UserFactory $userFactory,
		private readonly RemoteUserResolver $userResolver,
	) {
	}

	/**
	 * Makes an account for each name with the prefix that something is credited to, and credits it to the account.
	 * A name that a user has here already is not touched, and what was done by that name stays credited to the name
	 * with the prefix. An account that was made before is found again by the ID that the user has on the imported
	 * wiki, and is given the name that the user has now if the account is still without a password.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl The address of the API to read.
	 * @param string $source The address that the wiki was asked for with, which its accounts are remembered by.
	 * @param string $target The database name of the wiki that is imported into.
	 * @param string $userPrefix The prefix of the names of users that are not on this wiki.
	 * @param callable(int, int): void $onBatch Called after each batch, with how many names are done.
	 * @return array{
	 *  created: int, converted: int, kept: int, missing: int, conflicts: int, renamed: int, granted: int,
	 *  suffixed: int
	 * }
	 * @throws RemoteWikiException
	 */
	public function importUsers(
		RemoteFetcher $fetcher,
		string $apiUrl,
		string $source,
		string $target,
		string $userPrefix,
		callable $onBatch
	): array {
		$result = [
			'created' => 0,
			'converted' => 0,
			'kept' => 0,
			'missing' => 0,
			'conflicts' => 0,
			'renamed' => 0,
			'granted' => 0,
			'suffixed' => 0,
		];

		$giveGroups = $this->groupGranter->getMode() === RemoteGroupGranter::MODE_IMPORT;
		$last = 0;
		$done = 0;

		while ( true ) {
			$actors = $this->getPrefixedActors( $userPrefix, $last );
			if ( !$actors ) {
				break;
			}

			$last = max( array_keys( $actors ) );
			$names = array_map(
				static fn ( string $actor ): string => substr( $actor, strlen( $userPrefix ) + 1 ),
				$actors
			);

			$remoteUsers = $this->reader->lookupUsers( $fetcher, $apiUrl, array_values( array_unique( $names ) ) );
			$known = $this->idMap->getMany(
				$source,
				$target,
				RemoteIdType::User,
				array_values( array_map( static fn ( RemoteUser $user ): int => $user->id, $remoteUsers ) )
			);

			$pairs = [];
			$accounts = [];
			$fresh = [];
			foreach ( array_keys( $actors ) as $actorId ) {
				$remoteUser = $remoteUsers[$names[$actorId]] ?? null;
				if ( $remoteUser === null ) {
					$result['missing']++;
					continue;
				}

				if ( isset( $known[$remoteUser->id] ) ) {
					$user = $this->userFactory->newFromId( $known[$remoteUser->id] );
					if ( !$user->isRegistered() ) {
						$result['missing']++;
						continue;
					}

					// An account that has the suffix is waiting for the name to be free.
					if ( $user->getName() !== $remoteUser->name &&
						$this->renameStub( $user->getId(), $user->getName(), $remoteUser->name )
					) {
						$result['renamed']++;
						$user = $this->userFactory->newFromId( $user->getId() );
					}
				} else {
					$user = $this->makeStub( $remoteUser );
					if ( $user === null ) {
						$result['kept']++;
						continue;
					}

					$pairs[$remoteUser->id] = $user->getId();
					$known[$remoteUser->id] = $user->getId();
					$fresh[$actorId] = true;
					$result['created']++;
					if ( $user->getName() !== $remoteUser->name ) {
						$result['suffixed']++;
					}

					if ( $giveGroups ) {
						$given = $this->groupGranter->grant( $user, $remoteUser->groups, $apiUrl );
						$result['granted'] += count( $given );
					}
				}

				$accounts[$actorId] = $user;
			}

			$this->idMap->setMany( $source, $target, RemoteIdType::User, $pairs );

			foreach ( $accounts as $actorId => $user ) {
				if ( $this->convertActor( $actorId, $actors[$actorId], $user, isset( $fresh[$actorId] ) ) ) {
					$result['converted']++;
					continue;
				}

				$result['conflicts']++;
			}

			$done += count( $actors );
			$onBatch( $done, 0 );
		}

		// A user that did nothing here still has the groups that they had, as the groups of the wiki are what is read.
		if ( $giveGroups ) {
			foreach ( $this->groupGranter->filter( $this->reader->readGroupNames( $fetcher, $apiUrl ) ) as $group ) {
				foreach ( $this->reader->readGroupMembers( $fetcher, $apiUrl, $group ) as $names ) {
					$made = $this->makeStubs(
						$apiUrl,
						$source,
						$target,
						array_values( $this->reader->lookupUsers( $fetcher, $apiUrl, $names ) ),
						true
					);

					$result['created'] += $made['created'];
					$result['suffixed'] += $made['suffixed'];
					$result['granted'] += $made['granted'];
				}
			}
		}

		return $result;
	}

	/**
	 * Copies the blocks of users, addresses and ranges. A user that has no account gets one, if accounts are made,
	 * as that is where the block goes. A block of part of the wiki keeps the pages, namespaces and actions that it
	 * was for, and one that hides the name of the user is only copied if the deleted things are imported as well.
	 * Those that are here already are left alone.
	 *
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param string $apiUrl The address of the API to read.
	 * @param string $source The address that the wiki was asked for with, which its accounts are remembered by.
	 * @param string $target The database name of the wiki that is imported into.
	 * @param array<int, array{name: string, canonical: string, content: bool}> $namespaces The namespaces of the
	 *  imported wiki, by their IDs.
	 * @param ExternalUserNames $userNames What the names of the users that blocked are turned into.
	 * @param bool $hidden Whether the blocks that hide the name of the user are copied.
	 * @param bool $makeUsers Whether a user that is blocked, and has no account, is given one.
	 * @param callable(int, int): void $onBatch Called after each batch, with how many blocks are done.
	 * @return array{added: int, skipped: int, created: int}
	 * @throws RemoteWikiException
	 */
	public function importBlocks(
		RemoteFetcher $fetcher,
		string $apiUrl,
		string $source,
		string $target,
		array $namespaces,
		ExternalUserNames $userNames,
		bool $hidden,
		bool $makeUsers,
		callable $onBatch
	): array {
		$added = 0;
		$skipped = 0;
		$created = 0;
		$now = wfTimestampNow();
		$giveGroups = $this->groupGranter->getMode() === RemoteGroupGranter::MODE_IMPORT;

		foreach ( $this->reader->readBlocks( $fetcher, $apiUrl ) as $batch ) {
			$skipped += $batch['skipped'];
			$stubs = $this->idMap->getMany(
				$source,
				$target,
				RemoteIdType::User,
				array_values( array_map( static fn ( RemoteBlock $block ): int => $block->userId, $batch['blocks'] ) )
			);

			if ( $makeUsers ) {
				$names = [];
				foreach ( $batch['blocks'] as $block ) {
					if ( $block->userId > 0 && !isset( $stubs[$block->userId] ) && ( $hidden || !$block->hidden ) &&
						( $block->expiry === 'infinity' || wfTimestamp( TimestampFormat::MW, $block->expiry ) > $now )
					) {
						$names[] = $block->target;
					}
				}

				if ( $names ) {
					$found = $this->reader->lookupUsers( $fetcher, $apiUrl, array_values( array_unique( $names ) ) );
					$made = $this->makeStubs(
						$apiUrl,
						$source,
						$target,
						array_values( $found ),
						$giveGroups
					);

					foreach ( $made['users'] as $remoteId => $user ) {
						$stubs[$remoteId] = $user->getId();
					}

					$created += $made['created'];
				}
			}

			foreach ( $batch['blocks'] as $block ) {
				$expiry = $block->expiry === 'infinity' ?
					'infinity' :
					wfTimestamp( TimestampFormat::MW, $block->expiry );

				$stub = isset( $stubs[$block->userId] ) ?
					$this->userFactory->newFromId( $stubs[$block->userId] ) :
					null;
				$address = $block->userId === 0 && IPUtils::isIPAddress( $block->target ) ? $block->target : null;
				$restrictions = $block->partial ? $this->getRestrictions( $block, $namespaces ) : [];

				if ( $expiry === false ||
					( $expiry !== 'infinity' && $expiry <= $now ) ||
					( $stub === null && $address === null ) ||
					( $block->hidden && !$hidden ) ||
					( $block->partial && !$restrictions )
				) {
					$skipped++;
					continue;
				}

				if ( $this->blockStore->newFromTarget( $stub ?? $address ) !== null ) {
					continue;
				}

				$new = $this->blockStore->newUnsaved( [
					'targetUser' => $stub,
					'address' => $address,
					'by' => $this->userResolver->resolve( $block->by !== '' ? $block->by : 'Unknown user', $userNames ),
					'reason' => $block->reason,
					'timestamp' => $block->timestamp,
					'expiry' => $expiry,
					'createAccount' => $block->noCreate,
					'enableAutoblock' => $block->autoBlock,
					'blockEmail' => $block->noEmail,
					'allowUsertalk' => $block->allowUserTalk,
					'anonOnly' => $block->anonOnly,
					'hideName' => $block->hidden,
					'sitewide' => !$block->partial,
				] );
				$new->setRestrictions( $restrictions );

				if ( $this->blockStore->insertBlock( $new ) === false ) {
					$skipped++;
					continue;
				}

				$added++;
			}

			$onBatch( $added + $skipped, 0 );
		}

		return [ 'added' => $added, 'skipped' => $skipped, 'created' => $created ];
	}

	/**
	 * The accounts that were made for a wiki, which is what is credited for the users that have one.
	 *
	 * @return array<string, string> The names of the accounts, by the names that the users have on the imported wiki.
	 */
	public function loadStubs( string $source, string $target ): array {
		$ids = $this->idMap->getAllLocalIds( $source, $target, RemoteIdType::User );
		$dbr = $this->connectionProvider->getReplicaDatabase();

		$stubs = [];
		foreach ( array_chunk( $ids, self::BATCH_SIZE ) as $chunk ) {
			$names = $dbr->newSelectQueryBuilder()
				->select( 'user_name' )
				->from( 'user' )
				->where( [ 'user_id' => $chunk ] )
				->caller( __METHOD__ )
				->fetchFieldValues();

			foreach ( $names as $name ) {
				$name = (string)$name;
				$stubs[self::getRemoteName( $name )] = $name;
			}
		}

		return $stubs;
	}

	/** The name that an account was made for, which is the name without the suffix. */
	public static function getRemoteName( string $name ): string {
		return str_ends_with( $name, self::CONFLICT_SUFFIX ) ?
			substr( $name, 0, -strlen( self::CONFLICT_SUFFIX ) ) :
			$name;
	}

	/**
	 * Gives an account that nobody has taken over the name that its user has on the imported wiki now. It is not
	 * renamed to a name that is in use, or if somebody has taken it over.
	 *
	 * @return bool Whether it was renamed.
	 */
	public function renameStub( int $userId, string $oldName, string $newName ): bool {
		if ( !$this->stubAccounts->isUnclaimed( $userId, $oldName, true ) ) {
			return false;
		}

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$taken = $dbw->newSelectQueryBuilder()
			->select( '1' )
			->from( 'user' )
			->where( [ 'user_name' => $newName ] )
			->caller( __METHOD__ )
			->fetchField();

		$actor = $dbw->newSelectQueryBuilder()
			->select( '1' )
			->from( 'actor' )
			->where( [ 'actor_name' => $newName ] )
			->caller( __METHOD__ )
			->fetchField();

		if ( $taken ||
			$actor ||
			$this->userFactory->newFromName( $newName ) === null ||
			!$this->stubAccounts->canTakeName( $newName )
		) {
			return false;
		}

		$dbw->newUpdateQueryBuilder()
			->update( 'user' )
			->set( [ 'user_name' => $newName, 'user_touched' => $dbw->timestamp() ] )
			->where( [ 'user_id' => $userId ] )
			->caller( __METHOD__ )
			->execute();

		$dbw->newUpdateQueryBuilder()
			->update( 'actor' )
			->set( [ 'actor_name' => $newName ] )
			->where( [ 'actor_user' => $userId ] )
			->caller( __METHOD__ )
			->execute();

		$this->actorStore->deleteUserIdentityFromCache( new UserIdentityValue( $userId, $oldName ) );
		$this->actorStore->deleteUserIdentityFromCache( new UserIdentityValue( $userId, $newName ) );
		$this->userFactory->newFromId( $userId )->invalidateCache();

		return true;
	}

	/**
	 * @return array<int, string> The names of the actors that are not of an account and have the prefix, by their
	 *  IDs, from the one after the last that was handled.
	 */
	private function getPrefixedActors( string $userPrefix, int $after ): array {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		$rows = $dbw->newSelectQueryBuilder()
			->select( [ 'actor_id', 'actor_name' ] )
			->from( 'actor' )
			->where( [ 'actor_user' => null ] )
			->andWhere( $dbw->expr( 'actor_id', '>', $after ) )
			->andWhere( $dbw->expr(
				'actor_name',
				IExpression::LIKE,
				new LikeValue( $userPrefix . '>', $dbw->anyString() )
			) )
			->orderBy( 'actor_id' )
			->limit( self::BATCH_SIZE )
			->caller( __METHOD__ )
			->fetchResultSet();

		$actors = [];
		foreach ( $rows as $row ) {
			$actors[(int)$row->actor_id] = (string)$row->actor_name;
		}

		return $actors;
	}

	/**
	 * Makes what was credited to a name with the prefix be credited to the account.
	 *
	 * @param int $actorId The actor with the prefix.
	 * @param string $actorName The name of that actor.
	 * @param User $user The account that it is credited to from now on.
	 * @param bool $fresh Whether the account was made just now, so the actor that making it added has nothing
	 *  credited to it and is replaced by the one that is converted.
	 * @return bool False if the account has something credited to it already.
	 */
	private function convertActor( int $actorId, string $actorName, User $user, bool $fresh ): bool {
		$dbw = $this->connectionProvider->getPrimaryDatabase();
		if ( $fresh ) {
			$dbw->newDeleteQueryBuilder()
				->deleteFrom( 'actor' )
				->where( [ 'actor_user' => $user->getId() ] )
				->andWhere( $dbw->expr( 'actor_id', '!=', $actorId ) )
				->caller( __METHOD__ )
				->execute();
		}

		$exists = $dbw->newSelectQueryBuilder()
			->select( '1' )
			->from( 'actor' )
			->where( [
				$dbw->expr( 'actor_id', '!=', $actorId ),
				$dbw->orExpr( [
					$dbw->expr( 'actor_user', '=', $user->getId() ),
					$dbw->expr( 'actor_name', '=', $user->getName() ),
				] ),
			] )
			->caller( __METHOD__ )
			->fetchField();

		// The account has something credited to it already, and the two cannot be one without moving it all.
		if ( $exists ) {
			return false;
		}

		$dbw->newUpdateQueryBuilder()
			->update( 'actor' )
			->set( [ 'actor_user' => $user->getId(), 'actor_name' => $user->getName() ] )
			->where( [ 'actor_id' => $actorId ] )
			->caller( __METHOD__ )
			->execute();

		$this->actorStore->deleteUserIdentityFromCache( new UserIdentityValue( 0, $actorName ) );
		$this->actorStore->deleteUserIdentityFromCache( new UserIdentityValue( $user->getId(), $user->getName() ) );

		return true;
	}

	/**
	 * @param RemoteBlock $block
	 * @param array<int, array{name: string, canonical: string, content: bool}> $namespaces
	 * @return list<PageRestriction|NamespaceRestriction|ActionRestriction>
	 */
	private function getRestrictions( RemoteBlock $block, array $namespaces ): array {
		$restrictions = [];

		foreach ( $block->pages as $page ) {
			$title = $this->titleMapper->map( $page['ns'], $page['title'], $namespaces );
			if ( $title !== null && $title->getArticleID() > 0 ) {
				$restrictions[] = new PageRestriction( 0, $title->getArticleID() );
			}
		}

		foreach ( $block->namespaces as $namespace ) {
			$title = $this->titleMapper->map( $namespace, 'X', $namespaces );
			if ( $title !== null ) {
				$restrictions[] = new NamespaceRestriction( 0, $title->getNamespace() );
			}
		}

		foreach ( $block->actions as $action ) {
			if ( isset( self::ACTIONS[$action] ) ) {
				$restrictions[] = new ActionRestriction( 0, self::ACTIONS[$action] );
			}
		}

		return $restrictions;
	}

	/**
	 * Makes the account of a user. A name that a user here has, that is reserved or that a global account has gets the
	 * suffix, as the grabbers do, and a name that cannot be used here is not given an account.
	 *
	 * @return ?User Null if the name cannot be used, or the name with the suffix is taken too.
	 */
	private function makeStub( RemoteUser $remoteUser ): ?User {
		$user = $this->userFactory->newFromName( $remoteUser->name );
		if ( $user === null ) {
			return null;
		}

		$suffixed = false;
		if ( $user->isRegistered() || !$this->stubAccounts->canTakeName( $user->getName() ) ) {
			$suffixed = true;
			// The suffix is not allowed in a name, so the name is not checked.
			$user = $this->userFactory->newFromName(
				$user->getName() . self::CONFLICT_SUFFIX,
				UserRigorOptions::RIGOR_NONE
			);
			if ( $user === null || $user->isRegistered() ) {
				return null;
			}
		}

		$user->addToDatabase();
		if ( !$user->isRegistered() ) {
			return null;
		}

		// A name with the suffix cannot be a global one. If the global account cannot be made, which is only so if
		// someone just made one of the name, the stub is left as it is and the claim makes it take another name.
		if ( !$suffixed ) {
			$this->stubAccounts->registerGlobally( $user );
		}

		$this->setDetails( $user->getId(), $remoteUser );

		return $user;
	}

	/**
	 * Makes an account for each of the users that does not have one.
	 *
	 * @param string $apiUrl The address of the API of the imported wiki.
	 * @param string $source The address that the wiki was asked for with, which its accounts are remembered by.
	 * @param string $target The database name of the wiki that is imported into.
	 * @param list<RemoteUser> $remoteUsers
	 * @param bool $giveGroups Whether the groups that they had are given to the accounts that are made.
	 * @return array{users: array<int, User>, created: int, suffixed: int, granted: int} The accounts, by the IDs that
	 *  the users have on the imported wiki, whether they were made now or not.
	 */
	private function makeStubs(
		string $apiUrl,
		string $source,
		string $target,
		array $remoteUsers,
		bool $giveGroups
	): array {
		$result = [ 'users' => [], 'created' => 0, 'suffixed' => 0, 'granted' => 0 ];
		$known = $this->idMap->getMany(
			$source,
			$target,
			RemoteIdType::User,
			array_values( array_map( static fn ( RemoteUser $user ): int => $user->id, $remoteUsers ) )
		);

		$pairs = [];
		foreach ( $remoteUsers as $remoteUser ) {
			if ( isset( $known[$remoteUser->id] ) ) {
				$user = $this->userFactory->newFromId( $known[$remoteUser->id] );
				if ( $user->isRegistered() ) {
					$result['users'][$remoteUser->id] = $user;
				}

				continue;
			}

			$user = $this->makeStub( $remoteUser );
			if ( $user === null ) {
				continue;
			}

			$pairs[$remoteUser->id] = $user->getId();
			$result['users'][$remoteUser->id] = $user;
			$result['created']++;
			if ( $user->getName() !== $remoteUser->name ) {
				$result['suffixed']++;
			}

			if ( $giveGroups ) {
				$result['granted'] += count( $this->groupGranter->grant( $user, $remoteUser->groups, $apiUrl ) );
			}
		}

		$this->idMap->setMany( $source, $target, RemoteIdType::User, $pairs );

		return $result;
	}

	/** Gives an account the day that the user registered on the imported wiki and the edits that they made. */
	private function setDetails( int $userId, RemoteUser $remoteUser ): void {
		$set = [ 'user_editcount' => $remoteUser->editCount ];
		$registration = $remoteUser->registration === '' ?
			false :
			wfTimestamp( TimestampFormat::MW, $remoteUser->registration );

		$dbw = $this->connectionProvider->getPrimaryDatabase();
		if ( $registration !== false ) {
			$set['user_registration'] = $dbw->timestamp( $registration );
		}

		$dbw->newUpdateQueryBuilder()
			->update( 'user' )
			->set( $set )
			->where( [ 'user_id' => $userId ] )
			->caller( __METHOD__ )
			->execute();
	}
}
