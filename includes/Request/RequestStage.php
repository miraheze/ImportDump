<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Request;

use function array_column;
use function array_filter;
use function array_search;
use function array_values;
use function in_array;

/** The stages of an import, in the order that the job runs them. */
enum RequestStage: string {

	case Download = 'download';
	case Namespaces = 'namespaces';
	case Import = 'import';
	case DeletedPages = 'deletedpages';
	case Logs = 'logs';
	case Extras = 'extras';
	case Files = 'files';
	case DeletedFiles = 'deletedfiles';
	case Users = 'users';
	case SiteStats = 'sitestats';
	case TextIndex = 'textindex';
	case RecentChanges = 'recentchanges';
	case RefreshLinks = 'refreshlinks';
	case Counts = 'counts';
	case Images = 'images';

	/** The stages that only a request that imports a wiki from its address has. */
	private const array REMOTE_ONLY = [
		self::Namespaces,
		self::DeletedPages,
		self::Logs,
		self::Extras,
		self::Files,
		self::DeletedFiles,
		self::Users,
	];

	/**
	 * The stages that a request of this type goes through, in order.
	 *
	 * @return list<self>
	 */
	public static function forType( RequestType $type ): array {
		if ( $type === RequestType::Images ) {
			return [ self::Images ];
		}

		return array_values( array_filter(
			self::cases(),
			static fn ( self $stage ): bool => $stage !== self::Images &&
				// A wiki that is imported from its address has no file to download.
				( $stage !== self::Download || $type !== RequestType::Remote ) &&
				( !in_array( $stage, self::REMOTE_ONLY, true ) || $type === RequestType::Remote )
		) );
	}

	/** The place of this stage in the order, starting at 0. */
	public function getPosition(): int {
		return (int)array_search( $this->value, array_column( self::cases(), 'value' ), true );
	}

	/**
	 * Whether the pages are already in the wiki when this stage starts. What a wiki that is imported from its
	 * address has besides its pages comes after them, but the pages are read again when it starts again at one of
	 * those stages, so they are not counted.
	 */
	public function hasImported(): bool {
		return $this !== self::Images && $this->getPosition() >= self::SiteStats->getPosition();
	}

	/** The message key of the name of this stage. */
	public function getLabelKey(): string {
		return 'requestimport-stage-' . $this->value;
	}
}
