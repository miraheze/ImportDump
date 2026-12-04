<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Claim;

use MediaWiki\Logging\ManualLogEntry;
use MediaWiki\RenameUser\RenameUserFactory;
use MediaWiki\Session\Session;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use MediaWiki\User\UserNameUtils;
use MediaWiki\User\UserRigorOptions;
use MediaWiki\WikiMap\WikiMap;
use Miraheze\RequestImport\Remote\RemoteGroupGranter;
use Miraheze\RequestImport\Remote\RemoteIdMap;
use Miraheze\RequestImport\Remote\RemoteIdType;
use Miraheze\RequestImport\Remote\RemoteUserImporter;
use Miraheze\RequestImport\Remote\RemoteUserReader;
use Miraheze\RequestImport\Remote\RemoteWikiClient;
use Miraheze\RequestImport\Remote\RemoteWikiException;
use Psr\Log\LoggerInterface;
use StatusValue;
use Wikimedia\ObjectCache\WANObjectCache;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Timestamp\ConvertibleTimestamp;
use Wikimedia\Timestamp\TimestampFormat;
use function array_chunk;
use function array_shift;
use function array_unshift;
use function hash_hmac;
use function intdiv;
use function is_array;
use function is_string;
use function md5;
use function parse_url;
use function preg_replace;
use function rawurlencode;
use function str_contains;
use function str_ends_with;
use function strtotime;
use function substr;
use function trim;
use function wfTimestamp;
use const PHP_URL_HOST;

/**
 * Lets a user take over the account that an import made for them, once they have shown that they are the user
 * of that name on the imported wiki by an edit there.
 */
class ClaimService {

	/** How many minutes ago the edit that shows who the user is can have been made. */
	private const int EDIT_MINUTES = 10;

	/** How many edits of the user page are read to check them, as a page with more is not checked. */
	private const int MAX_EDITS = 50;

	public function __construct(
		private readonly ?CentralAuthClaimer $centralAuth,
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteGroupGranter $groupGranter,
		private readonly RemoteIdMap $idMap,
		private readonly LoggerInterface $logger,
		private readonly RemoteWikiClient $client,
		private readonly RemoteUserReader $reader,
		private readonly RenameUserFactory $renameUserFactory,
		private readonly string $secret,
		private readonly StubAccounts $stubAccounts,
		private readonly UserFactory $userFactory,
		private readonly UserNameUtils $userNameUtils,
		private readonly WANObjectCache $cache,
	) {
	}

	/** Whether the accounts of any import are left to take over, which is looked up at most every few minutes. */
	public function hasClaimable(): bool {
		$target = WikiMap::getCurrentWikiId();
		$fname = __METHOD__;

		return (bool)$this->cache->buildGetWithSetCallback()
			->key( 'RequestImport', 'claimable', $target )
			->lifetime( 300 )
			->callback( function () use ( $target, $fname ): int {
				$ids = $this->idMap->getAllLocalIds( null, $target, RemoteIdType::User );
				$dbr = $this->connectionProvider->getReplicaDatabase();
				foreach ( array_chunk( $ids, 500 ) as $chunk ) {
					$found = $dbr->newSelectQueryBuilder()
						->select( '1' )
						->from( 'user' )
						->where( [ 'user_id' => $chunk, 'user_password' => '', 'user_is_temp' => 0 ] )
						->caller( $fname )
						->fetchField();

					if ( $found ) {
						return 1;
					}
				}

				return 0;
			} )
			->fetch();
	}

	/**
	 * Finds the account that a name is of, if it can be taken over. The same answer is given for a name that does
	 * not exist and one that cannot be taken over.
	 *
	 * @return StatusValue With the ClaimTarget as value if it is good.
	 */
	public function findClaim( string $name ): StatusValue {
		$canonical = $this->userNameUtils->getCanonical(
			RemoteUserImporter::getRemoteName( trim( $name ) ),
			UserRigorOptions::RIGOR_VALID
		);

		if ( $canonical === false ) {
			return StatusValue::newFatal( 'requestimport-claim-error-unavailable' );
		}

		// An account with the suffix was made for a name that was in use here or is reserved, so it is found too.
		// A name that cannot be used here is only found through the account with the suffix.
		$candidates = [ $canonical . RemoteUserImporter::CONFLICT_SUFFIX ];
		if ( $this->userNameUtils->isUsable( $canonical ) ) {
			array_unshift( $candidates, $canonical );
		}

		foreach ( $candidates as $candidate ) {
			$found = $this->findTarget( $candidate );
			if ( $found !== null ) {
				return StatusValue::newGood( $found );
			}
		}

		return StatusValue::newFatal( 'requestimport-claim-error-unavailable' );
	}

	private function findTarget( string $name ): ?ClaimTarget {
		// The suffix is not allowed in a name, so the name is not checked.
		$user = $this->userFactory->newFromName( $name, UserRigorOptions::RIGOR_NONE );
		if ( $user === null || !$user->isRegistered() ) {
			return null;
		}

		$source = $this->idMap->findSource( WikiMap::getCurrentWikiId(), RemoteIdType::User, $user->getId() );
		if ( $source === null || !$this->stubAccounts->isUnclaimed( $user->getId(), $user->getName(), false ) ) {
			return null;
		}

		return new ClaimTarget( $user, $source['source'], $source['remoteId'] );
	}

	/** The code for the period that it is now, which is put on the imported wiki to show who a user is. */
	public function getCurrentToken( ClaimTarget $target, Session $session ): string {
		return $this->generateToken( $target, $session, $this->getPeriod( ConvertibleTimestamp::time() ) );
	}

	/** The code of a period, which only works for this visit. A new one is made every few minutes. */
	public function generateToken( ClaimTarget $target, Session $session, int $period ): string {
		$hash = hash_hmac(
			'sha256',
			"{$target->user->getName()}\n{$target->source}\n{$session->getId()}\n$period",
			$this->secret
		);

		return substr( $hash, 0, 24 );
	}

	private function getPeriod( int $time ): int {
		return intdiv( $time, self::EDIT_MINUTES * 60 );
	}

	/** The address where the user makes the edit that shows who they are. */
	public function getRemoteUrl( ClaimTarget $target ): string {
		$base = preg_replace( '/api\.php$/', 'index.php', $target->source );
		return $base . '?title=User:' . rawurlencode( $this->getRemoteName( $target ) ) . '&action=edit';
	}

	/** The name that the user has on the imported wiki, which is the name of the account without the suffix. */
	public function getRemoteName( ClaimTarget $target ): string {
		return RemoteUserImporter::getRemoteName( $target->user->getName() );
	}

	/**
	 * Checks that the latest edit of the page of the user on the imported wiki was made by that user a short while
	 * ago and has the code in the text of the page.
	 *
	 * The summary does not count, as an undo or a rollback puts the name of the reverted user in it. The code also
	 * does not count if anyone else had it on the page, as they could have put it there to be kept by the next edit
	 * of the user. So every edit since the code before this one was made is read, and the check fails if one cannot
	 * be read or there are too many.
	 */
	public function verify( ClaimTarget $target, Session $session ): StatusValue {
		$key = $this->cache->makeKey(
			'requestimport',
			'claimverified',
			md5( $target->user->getName() . "\n" . $target->source . "\n" . $session->getId() )
		);

		if ( $this->cache->getWithInfo( $key )->exists() ) {
			return StatusValue::newGood();
		}

		$now = ConvertibleTimestamp::time();
		$period = $this->getPeriod( $now );
		$tokens = [
			$this->generateToken( $target, $session, $period ),
			$this->generateToken( $target, $session, $period - 1 ),
		];

		$remoteName = $this->getRemoteName( $target );

		try {
			$info = $this->client->connect( $target->source, null );
			$response = $this->client->query( $this->client->openReader( $info->apiUrl, null ), $info->apiUrl, [
				'prop' => 'revisions',
				'titles' => 'User:' . $remoteName,
				'rvprop' => 'content|timestamp|user|userid',
				'rvlimit' => self::MAX_EDITS,
				'rvslots' => 'main',
				'rvend' => (string)wfTimestamp( TimestampFormat::ISO_8601, ( $period - 1 ) * self::EDIT_MINUTES * 60 ),
			] );
		} catch ( RemoteWikiException $e ) {
			$this->logger->warning( 'Could not read {source} to verify a claim: {message}', [
				'source' => $target->source,
				'message' => $e->getMessage(),
			] );

			return StatusValue::newFatal( 'requestimport-claim-token-unreadable' );
		}

		// Edits that are not all read cannot be told apart from ones that put the code there.
		if ( isset( $response['continue'] ) ) {
			return StatusValue::newFatal( 'requestimport-claim-token-unchecked' );
		}

		$pages = $response['query']['pages'] ?? [];
		$page = is_array( $pages ) ? ( $pages[0] ?? null ) : null;
		$revisions = is_array( $page ) && is_array( $page['revisions'] ?? null ) ? $page['revisions'] : [];

		$latest = array_shift( $revisions );
		$error = $this->checkLatest( $latest, $tokens, $target, $remoteName, $now ) ??
			$this->checkOthers( $revisions, $tokens, $target, $remoteName );

		if ( $error !== null ) {
			return StatusValue::newFatal( $error );
		}

		$this->cache->set( $key, 1, self::EDIT_MINUTES * 60 );
		return StatusValue::newGood();
	}

	/**
	 * @param mixed $revision The latest edit of the page of the user on the imported wiki.
	 * @param list<string> $tokens
	 * @return ?string The message of the problem with the edit, if it has one.
	 */
	private function checkLatest(
		mixed $revision,
		array $tokens,
		ClaimTarget $target,
		string $remoteName,
		int $now
	): ?string {
		if ( !is_array( $revision ) || !$this->hasToken( $this->getContent( $revision ), $tokens ) ) {
			return 'requestimport-claim-token-no-token';
		}

		if ( ( $revision['user'] ?? null ) !== $remoteName ) {
			return 'requestimport-claim-token-planted';
		}

		// Someone else can have the name on the imported wiki now, if the user of it was renamed or removed.
		if ( ( $revision['userid'] ?? null ) !== $target->remoteId ) {
			return 'requestimport-claim-token-wrong-account';
		}

		$time = is_string( $revision['timestamp'] ?? null ) ? strtotime( $revision['timestamp'] ) : false;
		if ( $time === false || $time < $now - self::EDIT_MINUTES * 60 ) {
			return 'requestimport-claim-token-no-recent-edit';
		}

		return null;
	}

	/**
	 * @param array<mixed> $revisions The edits before the latest one.
	 * @param list<string> $tokens
	 * @return ?string The message of the problem with the edits, if they have one.
	 */
	private function checkOthers( array $revisions, array $tokens, ClaimTarget $target, string $remoteName ): ?string {
		foreach ( $revisions as $revision ) {
			if ( !is_array( $revision ) ) {
				continue;
			}

			if (
				( $revision['user'] ?? null ) === $remoteName &&
				( $revision['userid'] ?? null ) === $target->remoteId
			) {
				continue;
			}

			$content = $this->getContent( $revision );
			if ( $content === null ) {
				return 'requestimport-claim-token-unchecked';
			}

			if ( $this->hasToken( $content, $tokens ) ) {
				return 'requestimport-claim-token-planted';
			}
		}

		return null;
	}

	/**
	 * @param array<mixed> $revision
	 * @return ?string Null if the text is hidden or missing.
	 */
	private function getContent( array $revision ): ?string {
		$main = $revision['slots']['main'] ?? null;
		return is_array( $main ) && is_string( $main['content'] ?? null ) ? $main['content'] : null;
	}

	/**
	 * @param ?string $text
	 * @param list<string> $tokens
	 */
	private function hasToken( ?string $text, array $tokens ): bool {
		foreach ( $tokens as $token ) {
			if ( $text !== null && str_contains( $text, $token ) ) {
				return true;
			}
		}

		return false;
	}

	/** Whether the name of the account has to be changed, as a global account has it already. */
	public function needsNewName( ClaimTarget $target ): bool {
		$name = $target->user->getName();

		// A name with the suffix cannot be used to log in, so the user has to choose another.
		return str_ends_with( $name, RemoteUserImporter::CONFLICT_SUFFIX ) ||
			( $this->centralAuth !== null && !$this->centralAuth->isNameFree( $name ) );
	}

	/**
	 * Gives the account a password, and a name if the one that it has is taken by a global account.
	 *
	 * @param ClaimTarget $target
	 * @param string $password
	 * @param string $newName The name that the account gets, which is only used if it needs a new one.
	 * @return StatusValue With the name of the account as value if it is good.
	 */
	public function claim( ClaimTarget $target, string $password, string $newName ): StatusValue {
		$user = $this->userFactory->newFromId( $target->user->getId() );
		$user->load( IDBAccessObject::READ_LATEST );
		$oldName = $user->getName();

		if ( !$this->stubAccounts->isUnclaimed( $user->getId(), $oldName, true ) ) {
			return StatusValue::newFatal( 'requestimport-claim-error-unavailable' );
		}

		$validity = $user->checkPasswordValidity( $password );
		if ( !$validity->isGood() ) {
			return $validity;
		}

		$rename = $this->needsNewName( $target );
		$newUser = $user;
		if ( $rename ) {
			$newUser = $this->userFactory->newFromName( trim( $newName ), UserRigorOptions::RIGOR_CREATABLE );
			if (
				$newUser === null ||
				$newUser->isRegistered() ||
				( $this->centralAuth !== null && !$this->centralAuth->isNameFree( $newUser->getName() ) )
			) {
				return StatusValue::newFatal( 'requestimport-claim-error-newname' );
			}

			$actor = $this->groupGranter->getActor();
			if ( $actor === null ) {
				return StatusValue::newFatal( 'requestimport-claim-error-failed' );
			}

			// The global account is renamed as one is, which renames the account here when its job is run.
			if ( $this->centralAuth !== null && $this->centralAuth->isTied( $oldName ) ) {
				if ( !$this->centralAuth->renameStub( $user, $newUser, $actor, $password ) ) {
					$this->logger->error( 'Could not rename the global account of {user} when it was taken over', [
						'user' => $oldName,
					] );

					return StatusValue::newFatal( 'requestimport-claim-error-failed' );
				}

				$this->finish( $target, $user, $newUser );
				return StatusValue::newGood( $newUser->getName() );
			}

			$renamed = $this->renameUserFactory->newRenameUser(
				$actor,
				$user,
				$newUser->getName(),
				'Name taken when the account was taken over',
				[ 'movePages' => true ]
			)->renameUnsafe();

			if ( !$renamed->isOK() ) {
				return StatusValue::newFatal( 'requestimport-claim-error-failed' );
			}

			$user = $this->userFactory->newFromName( $newUser->getName() );
			if ( $user === null ) {
				return StatusValue::newFatal( 'requestimport-claim-error-failed' );
			}

			$newUser = $user;
		}

		$done = $this->centralAuth !== null ?
			$this->centralAuth->register( $user, $password ) :
			$user->changeAuthenticationData( [ 'password' => $password, 'retype' => $password ] );

		if ( !$done ) {
			$this->logger->error( 'Could not set the password of {user} when it was taken over', [
				'user' => $user->getName(),
			] );

			if ( $rename ) {
				$this->renameBack( $user, $oldName );
			}

			return StatusValue::newFatal( 'requestimport-claim-error-failed' );
		}

		$this->finish( $target, $user, $newUser );

		return StatusValue::newGood( $user->getName() );
	}

	/** Whether the account is being given its new name, which is done by a job after a global account is renamed. */
	public function isRenaming( string $name ): bool {
		return $this->centralAuth !== null && $this->centralAuth->isBeingRenamed( $name );
	}

	private function finish( ClaimTarget $target, User $user, User $named ): void {
		$this->cache->delete( $this->cache->makeKey( 'RequestImport', 'claimable', WikiMap::getCurrentWikiId() ) );
		$this->log( $user, $named, $target->source );
		$this->giveGroups( $target, $user );
	}

	private function renameBack( User $user, string $oldName ): void {
		$actor = $this->groupGranter->getActor();
		if ( $actor === null ) {
			return;
		}

		$this->renameUserFactory->newRenameUser(
			$actor,
			$user,
			$oldName,
			'The account could not be taken over',
			[ 'movePages' => true ]
		)->renameUnsafe();
	}

	private function log( User $user, User $named, string $source ): void {
		$host = parse_url( $source, PHP_URL_HOST );
		$entry = new ManualLogEntry( 'requestimportclaim', 'claim' );
		$entry->setPerformer( $user );
		$entry->setTarget( $named->getUserPage() );
		$entry->setParameters( [ '4::wiki' => is_string( $host ) ? $host : $source ] );
		$entry->publish( $entry->insert() );
	}

	/** Gives the groups that the user has on the imported wiki, if the groups are given when it is taken over. */
	private function giveGroups( ClaimTarget $target, User $user ): void {
		if ( $this->groupGranter->getMode() !== RemoteGroupGranter::MODE_CLAIM ) {
			return;
		}

		try {
			$info = $this->client->connect( $target->source, null );
			$users = $this->reader->lookupUsers(
				$this->client->openReader( $info->apiUrl, null ),
				$info->apiUrl,
				[ $target->user->getName() ]
			);
		} catch ( RemoteWikiException $e ) {
			$this->logger->warning( 'Could not read the groups of {user} from {source}: {message}', [
				'user' => $user->getName(),
				'source' => $target->source,
				'message' => $e->getMessage(),
			] );

			return;
		}

		$remoteUser = $users[$target->user->getName()] ?? null;
		if ( $remoteUser !== null ) {
			$this->groupGranter->grant( $user, $remoteUser->groups, $target->source );
		}
	}
}
