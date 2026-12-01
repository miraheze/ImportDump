<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Wikimedia\Rdbms\IConnectionProvider;
use Wikimedia\Timestamp\TimestampFormat;
use function array_flip;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function max;
use function str_replace;
use function wfTimestamp;

/**
 * Compares every version of every file of the wiki that was imported, and the older versions with it, with the files
 * of this wiki, by their time, their size and the hash of the file. The files that were compared before are not
 * compared again, other than those of the last day before, so that a check that was stopped carries on.
 * A file that was left out of the import, such as for being too big, is told of as it is not here.
 */
class RemoteFileChecker {

	/** How many differences are kept to be shown. */
	private const int MAX_EXAMPLES = 20;

	public function __construct(
		private readonly IConnectionProvider $connectionProvider,
		private readonly RemoteFileReader $reader,
		private readonly RemoteSyncState $syncState,
	) {
	}

	/**
	 * @param RemoteFetcher $fetcher
	 * @param RemoteWikiInfo $info
	 * @param RemoteRequest $remote
	 * @param string $target
	 * @param ?callable(): bool $shouldStop Whether the time of the job is used, which is asked after each batch.
	 * @throws RemoteWikiException If the wiki cannot be read.
	 * @throws RemoteTimeLimitReached If the time is used before every file is compared. It can be started again.
	 */
	public function check(
		RemoteFetcher $fetcher,
		RemoteWikiInfo $info,
		RemoteRequest $remote,
		string $target,
		?callable $shouldStop
	): RemoteCheckResult {
		$source = $remote->apiUrl;
		$before = $this->syncState->get( $source, $target, RemoteSyncKind::FileCheck );
		$pageIds = $remote->options->pageIds ? array_flip( $remote->options->pageIds ) : null;

		$checked = 0;
		$problems = 0;
		$examples = [];
		$latest = '';

		$batches = $this->reader->readVersionHeaders(
			$fetcher,
			$info->apiUrl,
			RemoteSyncTime::getStart( $before )
		);

		foreach ( $batches as $headers ) {
			$wanted = [];
			foreach ( $headers as $header ) {
				if ( !$header['old'] ) {
					$latest = max( $latest, $header['timestamp'] );
				}

				if ( $pageIds === null || isset( $pageIds[$header['pageId']] ) ) {
					$wanted[] = $header;
				}
			}

			$names = array_values( array_unique( array_map(
				static fn ( array $header ): string => str_replace( ' ', '_', $header['name'] ),
				$wanted
			) ) );

			$current = $this->findLocal( 'image', 'img', $names );
			$old = $this->findLocal( 'oldimage', 'oi', $names );

			foreach ( $wanted as $header ) {
				$checked++;
				$name = str_replace( ' ', '_', $header['name'] );
				$key = $name . "\n" . wfTimestamp( TimestampFormat::MW, $header['timestamp'] );
				$row = $header['old'] ? ( $old[$key] ?? null ) : ( $current[$key] ?? null );
				$kind = $header['old'] ? 'older version' : 'version';

				$problem = match ( true ) {
					$row === null => "File {$header['name']} has no $kind from {$header['timestamp']} on this wiki",
					$row['size'] !== $header['size'] && $header['size'] > 0 =>
						"File {$header['name']} has a different size in its $kind from {$header['timestamp']}",
					$header['sha1'] !== '' && !RemoteHash::matches( $row['sha1'], $header['sha1'] ) =>
						"File {$header['name']} has a different file in its $kind from {$header['timestamp']}",
					default => null,
				};

				if ( $problem !== null ) {
					$problems++;
					if ( count( $examples ) < self::MAX_EXAMPLES ) {
						$examples[] = $problem;
					}
				}
			}

			if ( $latest !== '' ) {
				$reached = max( (string)wfTimestamp( TimestampFormat::MW, $latest ), $before ?? '' );
				$this->syncState->set( $source, $target, RemoteSyncKind::FileCheck, $reached );
			}

			if ( $shouldStop !== null && $shouldStop() ) {
				throw new RemoteTimeLimitReached( $info->files );
			}
		}

		return new RemoteCheckResult( 'File versions', $checked, $problems, 0, $examples, '' );
	}

	/**
	 * @param string $table The table of the current versions, or of the older ones.
	 * @param string $prefix What the fields of that table start with.
	 * @param list<string> $names The names of the files, as they are in the table.
	 * @return array<string, array{size: int, sha1: string}> By the name and the time, which is how a version is told.
	 */
	private function findLocal( string $table, string $prefix, array $names ): array {
		if ( !$names ) {
			return [];
		}

		$result = $this->connectionProvider->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( [ "{$prefix}_name", "{$prefix}_timestamp", "{$prefix}_size", "{$prefix}_sha1" ] )
			->from( $table )
			->where( [ "{$prefix}_name" => $names ] )
			->caller( __METHOD__ )
			->fetchResultSet();

		$rows = [];
		foreach ( $result as $row ) {
			$time = (string)wfTimestamp( TimestampFormat::MW, $row->{"{$prefix}_timestamp"} );
			$rows[$row->{"{$prefix}_name"} . "\n" . $time] = [
				'size' => (int)$row->{"{$prefix}_size"},
				'sha1' => (string)$row->{"{$prefix}_sha1"},
			];
		}

		return $rows;
	}
}
