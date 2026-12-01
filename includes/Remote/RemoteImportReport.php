<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use Wikimedia\Timestamp\TimestampFormat;
use function array_merge;
use function arsort;
use function implode;
use function number_format;
use function wfTimestamp;

/** Writes what an import did as the plain text that handlers read in the output of a request. */
final class RemoteImportReport {

	public static function format( RemoteRequest $remote, RemoteImportResult $result ): string {
		$lines = [ "Imported {$remote->siteName} ({$remote->apiUrl})" ];

		if ( $result->resumedFrom === null ) {
			$lines[] = 'This import read the wiki from the start.';
		} else {
			$time = wfTimestamp( TimestampFormat::DB, $result->resumedFrom );
			$lines[] = "This import brought an earlier one up to date. That one had reached $time UTC.";
		}

		if ( $result->resumedFrom !== null ) {
			$replay = $result->replay;
			$lines[] = 'Later changes: ' . number_format( $replay->moved ) . ' pages moved, ' .
				number_format( $replay->archived ) . ' pages deleted, ' .
				number_format( $replay->restored ) . ' edits restored, ' .
				number_format( $replay->merged ) . ' edits merged into other pages, ' .
				number_format( $replay->protections ) . ' protections put on again';
		}

		$lines[] = '';
		$lines[] = self::row( 'Edits', $result->added, $result->skipped, 'added' );

		if ( $remote->options->deleted ) {
			$lines[] = self::row( 'Deleted edits', $result->deletedAdded, $result->deletedSkipped, 'archived' );
		}

		$lines[] = self::row( 'File versions', $result->filesAdded, $result->filesSkipped, 'uploaded' );

		if ( $remote->options->deleted ) {
			$deletedFiles = $result->deletedFiles;
			$lines[] = self::row(
				'Deleted file versions',
				$deletedFiles->added,
				$deletedFiles->skipped,
				'archived'
			) . ', ' . number_format( $deletedFiles->missing ) . ' without their file';
		}

		if ( $remote->options->logs ) {
			$lines[] = self::row( 'Log lines', $result->logsAdded, $result->logsSkipped, 'added' );
		}

		$extras = $result->extras;
		if ( $remote->options->protections ) {
			$lines[] = self::row( 'Protections', $extras->protectionsAdded, $extras->protectionsSkipped, 'added' );
		}

		if ( $remote->options->interwiki ) {
			$lines[] = self::row( 'Interwiki', $extras->interwikiAdded, $extras->interwikiSkipped, 'added' );
		}

		if ( $remote->options->abuseFilters ) {
			$lines[] = self::row(
				'Abuse filters',
				$extras->abuseFiltersAdded,
				$extras->abuseFiltersSkipped,
				'added, all disabled'
			);
		}

		if ( $result->unsupported ) {
			$lines[] = '';
			$lines[] = 'Not available on this wiki, so these were left out of the edits that have them:';

			$unsupported = $result->unsupported;
			arsort( $unsupported );
			foreach ( $unsupported as $name => $count ) {
				$lines[] = '  ' . $name . ' (' . number_format( $count ) . ')';
			}
		}

		if ( $result->notices ) {
			$lines[] = '';
			$lines[] = 'Left out:';
			foreach ( $result->notices as $notice ) {
				$lines[] = "  $notice";
			}
		}

		return implode( "\n", array_merge( $lines, self::formatVerification( $result->verification ) ) ) . "\n";
	}

	/** @return list<string> */
	private static function formatVerification( RemoteVerification $verification ): array {
		$lines = [ '', 'Verification against the wiki:' ];
		$lines[] = '  Edits: ' . self::ratio( $verification->revisionsImported, $verification->revisionsExpected );
		$lines[] = '  Pages: ' . self::ratio( $verification->pagesImported, $verification->pagesExpected );
		$lines[] = '  Files: ' . self::ratio( $verification->filesPresent, $verification->filesExpected );

		$same = $verification->error === '';
		foreach ( $verification->checks as $check ) {
			if ( $check->error !== '' ) {
				$same = false;
				$lines[] = "  {$check->name} could not be compared ({$check->error}).";
				continue;
			}

			$text = "  {$check->name} compared one by one: " . number_format( $check->checked );
			if ( $check->repaired > 0 ) {
				$text .= ', ' . number_format( $check->repaired ) . ' put back';
			}

			if ( $check->problems > 0 ) {
				$text .= ', ' . number_format( $check->problems ) . ' not the same';
			}

			$lines[] = $text;
			foreach ( $check->examples as $example ) {
				$lines[] = '    ' . $example;
			}

			$same = $same && $check->problems === 0 && $check->repaired === 0;
		}

		if ( $verification->error !== '' ) {
			$lines[] = "  The counts could not be read ({$verification->error}).";
		} elseif ( $same ) {
			$lines[] = '  Everything that was compared is the same.';
		}

		return $lines;
	}

	private static function row( string $label, int $done, int $left, string $doneWord ): string {
		return "$label: " . number_format( $done ) . " $doneWord, " . number_format( $left ) . ' skipped';
	}

	/** Gives "94,100 of 94,200 (99.9%)", where the second number is what the wiki says it has. */
	private static function ratio( int $have, int $of ): string {
		$text = number_format( $have ) . ' of ' . number_format( $of );
		return $of > 0 ? $text . ' (' . number_format( $have * 100 / $of, 1 ) . '%)' : $text;
	}
}
