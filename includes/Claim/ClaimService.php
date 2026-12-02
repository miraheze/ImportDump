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
use function array_chunk;
use function hash_hmac;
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
use function time;
use function trim;
use const PHP_URL_HOST;

/**
 * Lets a user take over the account that an import made for them, once they have shown that they are the user
 * of that name on the imported wiki by an edit there.
 */
class ClaimService {

	/** How many minutes ago the edit that shows who the user is can have been made. */
	private const int EDIT_MINUTES = 10;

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
			->key( 'requestimport', 'claimable', $target )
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
		$canonical = $this->userNameUtils->getCanonical( $name, UserRigorOptions::RIGOR_USABLE );
		$user = $canonical === false ? null : $this->userFactory->newFromName( $canonical );
		$source = $user !== null && $user->isRegistered() ?
			$this->idMap->findSource( WikiMap::getCurrentWikiId(), RemoteIdType::User, $user->getId() ) :
			null;

		if (
			$user === null ||
			$source === null ||
			!$this->stubAccounts->isUnclaimed( $user->getId(), $user->getName(), false )
		) {
			return StatusValue::newFatal( 'requestimport-claim-error-unavailable' );
		}

		return StatusValue::newGood( new ClaimTarget( $user, $source['source'], $source['remoteId'] ) );
	}

	/** The code that is put on the imported wiki to show who a user is, which only works for this visit. */
	public function generateToken( ClaimTarget $target, Session $session ): string {
		$hash = hash_hmac(
			'sha256',
			"{$target->user->getName()}\n{$target->source}\n{$session->getId()}",
			$this->secret
		);

		return substr( $hash, 0, 24 );
	}

	/** The address where the user makes the edit that shows who they are. */
	public function getRemoteUrl( ClaimTarget $target ): string {
		$base = preg_replace( '/api\.php$/', 'index.php', $target->source );
		return $base . '?title=User:' . rawurlencode( $target->user->getName() ) . '&action=edit';
	}

	/**
	 * Checks that the latest edit of the page of the user on the imported wiki was made by that user a short
	 * while ago and has the code.
	 */
	public function verify( ClaimTarget $target, string $token ): StatusValue {
		$key = $this->cache->makeKey(
			'requestimport',
			'claimverified',
			md5( $target->user->getName() . "\n" . $target->source . "\n" . $token )
		);

		if ( $this->cache->getWithInfo( $key )->exists() ) {
			return StatusValue::newGood();
		}

		try {
			$info = $this->client->connect( $target->source, null );
			$response = $this->client->query( $this->client->openReader( $info->apiUrl, null ), $info->apiUrl, [
				'prop' => 'revisions',
				'titles' => 'User:' . $target->user->getName(),
				'rvprop' => 'comment|content|timestamp|user|userid',
				'rvlimit' => 1,
				'rvslots' => 'main',
			] );
		} catch ( RemoteWikiException $e ) {
			$this->logger->warning( 'Could not read {source} to verify a claim: {message}', [
				'source' => $target->source,
				'message' => $e->getMessage(),
			] );

			return StatusValue::newFatal( 'requestimport-claim-token-unreadable' );
		}

		$pages = $response['query']['pages'] ?? [];
		$page = is_array( $pages ) ? ( $pages[0] ?? null ) : null;
		$revision = is_array( $page ) && is_array( $page['revisions'][0] ?? null ) ? $page['revisions'][0] : null;
		if ( $revision === null ) {
			return StatusValue::newFatal( 'requestimport-claim-token-no-token' );
		}

		$time = is_string( $revision['timestamp'] ?? null ) ? strtotime( $revision['timestamp'] ) : false;
		if ( $time === false || $time < time() - self::EDIT_MINUTES * 60 ) {
			return StatusValue::newFatal( 'requestimport-claim-token-no-recent-edit' );
		}

		if ( ( $revision['user'] ?? null ) !== $target->user->getName() ) {
			return StatusValue::newFatal( 'requestimport-claim-token-username-no-match' );
		}

		// Someone else can have the name on the imported wiki now, if the user of it was renamed or removed.
		if ( ( $revision['userid'] ?? null ) !== $target->remoteId ) {
			return StatusValue::newFatal( 'requestimport-claim-token-wrong-account' );
		}

		$main = $revision['slots']['main'] ?? null;
		$content = is_array( $main ) && is_string( $main['content'] ?? null ) ? $main['content'] : '';
		$comment = is_string( $revision['comment'] ?? null ) ? $revision['comment'] : '';
		$text = $content . $comment;

		if ( $token === '' || !str_contains( $text, $token ) ) {
			return StatusValue::newFatal( 'requestimport-claim-token-no-token' );
		}

		$this->cache->set( $key, 1, self::EDIT_MINUTES * 60 );
		return StatusValue::newGood();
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

		$this->cache->delete( $this->cache->makeKey( 'requestimport', 'claimable', WikiMap::getCurrentWikiId() ) );
		$this->log( $user, $target->source );
		$this->giveGroups( $target, $user );

		return StatusValue::newGood( $user->getName() );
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

	private function log( User $user, string $source ): void {
		$host = parse_url( $source, PHP_URL_HOST );
		$entry = new ManualLogEntry( 'requestimportclaim', 'claim' );
		$entry->setPerformer( $user );
		$entry->setTarget( $user->getUserPage() );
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
