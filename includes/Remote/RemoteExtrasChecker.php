<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function array_diff;
use function array_filter;
use function array_flip;
use function array_keys;
use function array_map;
use function array_values;
use function count;
use function in_array;
use function max;
use function str_contains;
use function strtolower;
use function wfTimestamp;

/**
 * Compares what is kept next to the edits with the wiki that was imported: the edits that were deleted, the lines of
 * the logs, what restricts pages, the interwiki prefixes and the abuse filters. It reads, and changes nothing, as
 * what is not here is brought by an import that is started again.
 */
class RemoteExtrasChecker {

	/** The name that the wiki gives the Abuse Filter extension. */
	private const string ABUSE_FILTER_EXTENSION = 'Abuse Filter';

	/** How many differences are kept to be shown. */
	private const int MAX_EXAMPLES = 20;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteAbuseFilterReader $abuseFilterReader,
		private readonly RemoteIdMap $idMap,
		private readonly RemoteInterwikiReader $interwikiReader,
		private readonly RemoteInterwikiWriter $interwikiWriter,
		private readonly RemoteLogReader $logReader,
		private readonly RemoteProtectionReader $protectionReader,
		private readonly RemoteRevisionReader $revisionReader,
		private readonly RemoteSyncState $syncState,
		private readonly RemoteTitleMapper $titleMapper,
		private readonly bool $hasAbuseFilter,
	) {
	}

	/**
	 * @throws RemoteWikiException If the wiki cannot be read.
	 */
	public function checkDeletedEdits(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target
	): RemoteCheckResult {
		$source = $remote->apiUrl;
		$checked = 0;
		$problems = 0;
		$examples = [];

		$batches = $this->revisionReader->readDeletedHeaders(
			$fetcher,
			$info->apiUrl,
			$remote->options->namespaces
		);

		$pageIds = $remote->options->pageIds ? array_flip( $remote->options->pageIds ) : null;

		foreach ( $batches as $headers ) {
			$wanted = array_filter(
				$headers,
				static fn ( array $header ): bool => ( $pageIds === null || isset( $pageIds[$header['pageId']] ) ) &&
					( !$remote->options->skipComments || !str_contains( $header['title'], '@comment-' ) )
			);

			$ids = array_map( static fn ( array $header ): int => $header['id'], array_values( $wanted ) );
			// An edit that was made here before its page was deleted there is here with its page.
			$known = $this->idMap->getMany( $source, $target, RemoteIdType::Archive, $ids ) +
				$this->idMap->getMany( $source, $target, RemoteIdType::Revision, $ids );

			foreach ( $ids as $id ) {
				$checked++;
				if ( !isset( $known[$id] ) ) {
					$problems++;
					$examples = $this->addExample( $examples, "Deleted edit $id is not on this wiki" );
				}
			}
		}

		return new RemoteCheckResult( 'Deleted edits', $checked, $problems, 0, $examples, '' );
	}

	/**
	 * @param RemoteFetcher $fetcher What to read the wiki with, which is logged in if that is needed.
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target
	 * @param ?callable(): bool $shouldStop Whether the time of the job is used, which is asked after each batch.
	 * @throws RemoteWikiException If the wiki cannot be read.
	 * @throws RemoteTimeLimitReached If the time is used before every line is compared. It can be started again.
	 */
	public function checkLogs(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		?callable $shouldStop
	): RemoteCheckResult {
		$source = $remote->apiUrl;
		$before = $this->syncState->get( $source, $target, RemoteSyncKind::LogCheck );
		$logTypes = $remote->options->logTypes;
		$type = count( $logTypes ) === 1 ? $logTypes[0] : null;

		$checked = 0;
		$problems = 0;
		$examples = [];
		$latest = '';

		$batches = $this->logReader->read( $fetcher, $info->apiUrl, $type, RemoteSyncTime::getStart( $before ) );
		foreach ( $batches as $batch ) {
			$entries = count( $logTypes ) > 1 ?
				array_values( array_filter(
					$batch['entries'],
					static fn ( RemoteLogEntry $entry ): bool => in_array( $entry->type, $logTypes, true )
				) ) :
				$batch['entries'];

			$known = $this->idMap->getMany(
				$source,
				$target,
				RemoteIdType::Log,
				array_map( static fn ( RemoteLogEntry $entry ): int => $entry->id, $entries )
			);

			foreach ( $entries as $entry ) {
				$latest = max( $latest, $entry->timestamp );

				// A line whose page cannot be made on this wiki is left out by the import.
				$left = $entry->title !== '' &&
					!$this->titleMapper->map( $entry->namespace, $entry->title, $info->namespaces ) instanceof Title;

				if ( $left ) {
					continue;
				}

				$checked++;
				if ( !isset( $known[$entry->id] ) ) {
					$problems++;
					$examples = $this->addExample(
						$examples,
						"Log line {$entry->id} ({$entry->type}/{$entry->action}) is not on this wiki"
					);
				}
			}

			if ( $latest !== '' ) {
				$reached = max( (string)wfTimestamp( TimestampFormat::MW, $latest ), $before ?? '' );
				$this->syncState->set( $source, $target, RemoteSyncKind::LogCheck, $reached );
			}

			if ( $shouldStop !== null && $shouldStop() ) {
				throw new RemoteTimeLimitReached( $info->files );
			}
		}

		return new RemoteCheckResult( 'Log lines', $checked, $problems, 0, $examples, '' );
	}

	/** @throws RemoteWikiException If the wiki cannot be read. */
	public function checkProtections(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote
	): RemoteCheckResult {
		if ( $remote->options->pageIds ) {
			$batches = [ $this->protectionReader->readByPageIds( $fetcher, $info->apiUrl, $remote->options->pageIds ) ];
		} else {
			$batches = [];
			foreach ( array_keys( $info->namespaces ) as $id ) {
				$wanted = !$remote->options->namespaces || in_array( $id, $remote->options->namespaces, true );
				if ( $id >= 0 && $wanted ) {
					$batches[] = $this->protectionReader->readPages( $fetcher, $info->apiUrl, $id );
				}
			}

			$batches[] = $this->protectionReader->readTitles( $fetcher, $info->apiUrl );
		}

		$checked = 0;
		$problems = 0;
		$examples = [];

		foreach ( $batches as $generator ) {
			foreach ( $generator as $batch ) {
				$protections = [];
				foreach ( $batch['protections'] as $protection ) {
					$namespaces = $remote->options->namespaces;
					if ( $namespaces && !in_array( $protection->namespace, $namespaces, true ) ) {
						continue;
					}

					$title = $this->titleMapper->map( $protection->namespace, $protection->title, $info->namespaces );
					if ( $title instanceof Title ) {
						$protections[] = [ $title, $protection ];
					}
				}

				$pages = $this->findRestrictions( $protections );
				$titles = $this->findProtectedTitles( $protections );

				foreach ( $protections as [ $title, $protection ] ) {
					$checked++;
					$key = $title->getNamespace() . ':' . $title->getDBkey();
					$problem = $protection->exists ?
						$this->compareRestrictions( $title, $protection, $pages[$key] ?? [] ) :
						( isset( $titles[$key] ) || !isset( $protection->restrictions['create'] ) ?
							null :
							"{$title->getPrefixedText()} is not protected from being created on this wiki" );

					if ( $problem !== null ) {
						$problems++;
						$examples = $this->addExample( $examples, $problem );
					}
				}
			}
		}

		return new RemoteCheckResult( 'Protections', $checked, $problems, 0, $examples, '' );
	}

	/**
	 * @param Title $title
	 * @param RemoteProtection $protection
	 * @param array<string, array{level: string, expiry: string}> $local The types and levels that the page has here.
	 * @return ?string What differs, or null if the page is restricted as it is on the imported wiki.
	 */
	private function compareRestrictions( Title $title, RemoteProtection $protection, array $local ): ?string {
		foreach ( $protection->restrictions as $type => $restriction ) {
			if ( ( $local[$type]['level'] ?? null ) !== $restriction['level'] ) {
				return "{$title->getPrefixedText()} is not protected from $type at the level {$restriction['level']}" .
					' on this wiki';
			}
		}

		return null;
	}

	/**
	 * @param list<array{Title, RemoteProtection}> $protections
	 * @return array<string, array<string, array{level: string, expiry: string}>> By the namespace and the title.
	 */
	private function findRestrictions( array $protections ): array {
		$where = $this->makeWhere( $protections, 'page_namespace', 'page_title', true );
		if ( $where === null ) {
			return [];
		}

		$result = $this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( [ 'page_namespace', 'page_title', 'pr_type', 'pr_level' ] )
			->from( 'page' )
			->join( 'page_restrictions', null, 'pr_page = page_id' )
			->where( $where )
			->caller( __METHOD__ )
			->fetchResultSet();

		$found = [];
		foreach ( $result as $row ) {
			$found[$row->page_namespace . ':' . $row->page_title][(string)$row->pr_type] = [
				'level' => (string)$row->pr_level,
				'expiry' => '',
			];
		}

		return $found;
	}

	/**
	 * @param list<array{Title, RemoteProtection}> $protections
	 * @return array<string, true> By the namespace and the title.
	 */
	private function findProtectedTitles( array $protections ): array {
		$where = $this->makeWhere( $protections, 'pt_namespace', 'pt_title', false );
		if ( $where === null ) {
			return [];
		}

		$result = $this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( [ 'pt_namespace', 'pt_title' ] )
			->from( 'protected_titles' )
			->where( $where )
			->caller( __METHOD__ )
			->fetchResultSet();

		$found = [];
		foreach ( $result as $row ) {
			$found[$row->pt_namespace . ':' . $row->pt_title] = true;
		}

		return $found;
	}

	/**
	 * @param list<array{Title, RemoteProtection}> $protections
	 * @return ?string The condition that finds them, or null if there is none to find.
	 */
	private function makeWhere(
		array $protections,
		string $namespaceField,
		string $titleField,
		bool $exists
	): ?string {
		$pairs = [];
		foreach ( $protections as [ $title, $protection ] ) {
			if ( $protection->exists === $exists ) {
				$pairs[$title->getNamespace()][$title->getDBkey()] = true;
			}
		}

		$where = $pairs ?
			$this->connectionProvider->getPrimaryDatabase()->makeWhereFrom2d( $pairs, $namespaceField, $titleField ) :
			false;

		return $where === false ? null : $where;
	}

	/** @throws RemoteWikiException If the wiki cannot be read. */
	public function checkInterwiki(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote
	): RemoteCheckResult {
		$read = $this->interwikiReader->read( $fetcher, $info->apiUrl );

		$prefixes = [];
		foreach ( $read['interwikis'] as $interwiki ) {
			// The prefixes that the import leaves out are not looked for.
			$left = ( $remote->options->interlanguage && !$interwiki->interlanguage ) ||
				!$this->interwikiWriter->isValid( $interwiki );

			if ( !$left ) {
				$prefixes[] = strtolower( $interwiki->prefix );
			}
		}

		$present = $prefixes ?
			$this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
				->select( 'iw_prefix' )
				->from( 'interwiki' )
				->where( [ 'iw_prefix' => $prefixes ] )
				->caller( __METHOD__ )
				->fetchFieldValues() :
			[];

		$problems = 0;
		$examples = [];
		foreach ( array_diff( $prefixes, $present ) as $prefix ) {
			$problems++;
			$examples = $this->addExample( $examples, "The interwiki prefix $prefix is not on this wiki" );
		}

		return new RemoteCheckResult( 'Interwiki', count( $prefixes ), $problems, 0, $examples, '' );
	}

	/**
	 * @return ?RemoteCheckResult Null if there are no filters to compare, which is so for a wiki that has no
	 *  extension for them or has no place for them here.
	 * @throws RemoteWikiException If the wiki cannot be read.
	 */
	public function checkAbuseFilters(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target
	): ?RemoteCheckResult {
		if ( !$this->hasAbuseFilter || !in_array( self::ABUSE_FILTER_EXTENSION, $info->extensions, true ) ) {
			return null;
		}

		$checked = 0;
		$problems = 0;
		$examples = [];

		foreach ( $this->abuseFilterReader->read( $fetcher, $info->apiUrl ) as $batch ) {
			$known = $this->idMap->getMany(
				$remote->apiUrl,
				$target,
				RemoteIdType::AbuseFilter,
				array_map( static fn ( RemoteAbuseFilter $filter ): int => $filter->id, $batch['filters'] )
			);

			foreach ( $batch['filters'] as $filter ) {
				$checked++;
				if ( !isset( $known[$filter->id] ) ) {
					$problems++;
					$examples = $this->addExample( $examples, "Abuse filter {$filter->id} is not on this wiki" );
				}
			}
		}

		return new RemoteCheckResult( 'Abuse filters', $checked, $problems, 0, $examples, '' );
	}

	/**
	 * @param list<string> $examples
	 * @return list<string>
	 */
	private function addExample( array $examples, string $example ): array {
		if ( count( $examples ) < self::MAX_EXAMPLES ) {
			$examples[] = $example;
		}

		return $examples;
	}
}
