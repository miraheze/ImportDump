<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function array_filter;
use function array_keys;
use function array_values;
use function is_array;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function preg_match;
use function preg_split;
use function strlen;
use function trim;
use const JSON_THROW_ON_ERROR;
use const PREG_SPLIT_NO_EMPTY;

/** The extra content that a request of a wiki from its address asks to import. */
final readonly class RemoteImportOptions {

	/** The names of the options, which are also the keys of the setting that says which are allowed. */
	public const array NAMES = [
		'abusefilters',
		'blocks',
		'clearwiki',
		'deleted',
		'interlanguage',
		'interwiki',
		'logs',
		'preserveids',
		'protections',
		'skipcomments',
		'stubusers',
	];

	/** The names of the options that are a list of what to import, which is all of it if the list is empty. */
	public const array LIST_NAMES = [
		'logtypes',
		'namespaces',
		'pageids',
	];

	/** The names of the options that are an address. */
	public const array ADDRESS_NAMES = [
		'imagesurl',
	];

	/** The longest that an address of an option can be. */
	public const int MAX_ADDRESS_LENGTH = 255;

	/**
	 * @param bool $abuseFilters
	 * @param bool $blocks Whether the blocks are copied, with an account made for a blocked user if $stubUsers is on.
	 * @param bool $clearWiki Whether the wiki to import into is emptied first.
	 * @param bool $deleted
	 * @param bool $interlanguage
	 * @param bool $interwiki
	 * @param bool $logs
	 * @param bool $preserveIds
	 * @param bool $protections
	 * @param bool $skipComments
	 * @param bool $stubUsers Whether the names that did something get an account here.
	 * @param list<int> $namespaces The namespaces to import the pages of, or none to import all of them.
	 * @param list<string> $logTypes The types of logs to import, or none to import all of them.
	 * @param list<int> $pageIds The IDs that pages have on the imported wiki, to import only those pages and the
	 *  files that they are the pages of, or none to import all of them.
	 * @param string $imagesUrl The address of the folder of images of the wiki, such as https://example.org/images,
	 *  to take its deleted files from, or empty to take them from its page for restoring a file.
	 */
	public function __construct(
		public bool $abuseFilters,
		public bool $blocks,
		public bool $clearWiki,
		public bool $deleted,
		public bool $interlanguage,
		public bool $interwiki,
		public bool $logs,
		public bool $preserveIds,
		public bool $protections,
		public bool $skipComments,
		public bool $stubUsers,
		public array $namespaces,
		public array $logTypes,
		public array $pageIds,
		public string $imagesUrl,
	) {
	}

	/** No extra content, which is what a request gets when nothing else is allowed. */
	public static function none(): self {
		return new self( false, false, false, false, false, false, false, false, false, false, false, [], [], [], '' );
	}

	/** @param array<string, mixed> $values Whether each option is on, by name. A name that is left out is off. */
	public static function fromArray( array $values ): self {
		return new self(
			(bool)( $values['abusefilters'] ?? false ),
			(bool)( $values['blocks'] ?? false ),
			(bool)( $values['clearwiki'] ?? false ),
			(bool)( $values['deleted'] ?? false ),
			(bool)( $values['interlanguage'] ?? false ),
			(bool)( $values['interwiki'] ?? false ),
			(bool)( $values['logs'] ?? false ),
			(bool)( $values['preserveids'] ?? false ),
			(bool)( $values['protections'] ?? false ),
			(bool)( $values['skipcomments'] ?? false ),
			(bool)( $values['stubusers'] ?? false ),
			self::readNamespaces( $values['namespaces'] ?? [] ),
			self::readLogTypes( $values['logtypes'] ?? [] ),
			self::readPageIds( $values['pageids'] ?? [] ),
			self::readAddress( $values['imagesurl'] ?? '' ),
		);
	}

	/** Reads what toJson made, and gives none of the options for anything else. */
	public static function fromJson( string $json ): self {
		$values = json_decode( $json, true );
		return is_array( $values ) ? self::fromArray( $values ) : self::none();
	}

	/** @return array<string, mixed> */
	public function toArray(): array {
		return [
			'abusefilters' => $this->abuseFilters,
			'blocks' => $this->blocks,
			'clearwiki' => $this->clearWiki,
			'deleted' => $this->deleted,
			'interlanguage' => $this->interlanguage,
			'interwiki' => $this->interwiki,
			'logs' => $this->logs,
			'preserveids' => $this->preserveIds,
			'protections' => $this->protections,
			'skipcomments' => $this->skipComments,
			'stubusers' => $this->stubUsers,
			'logtypes' => $this->logTypes,
			'namespaces' => $this->namespaces,
			'pageids' => $this->pageIds,
			'imagesurl' => $this->imagesUrl,
		];
	}

	/**
	 * @param mixed $value A list, or the numbers of namespaces that are split by | or a comma.
	 * @return list<int>
	 */
	private static function readNamespaces( mixed $value ): array {
		$parts = is_string( $value ) ? preg_split( '/[|,\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) : $value;
		$namespaces = [];
		foreach ( is_array( $parts ) ? $parts : [] as $part ) {
			if ( is_int( $part ) || ( is_string( $part ) && preg_match( '/^-?\d+$/', $part ) ) ) {
				$namespaces[(int)$part] = (int)$part;
			}
		}

		return array_values( $namespaces );
	}

	/**
	 * @param mixed $value A list, or the names of log types that are split by | or a comma.
	 * @return list<string>
	 */
	private static function readLogTypes( mixed $value ): array {
		$parts = is_string( $value ) ? preg_split( '/[|,\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) : $value;
		$types = [];
		foreach ( is_array( $parts ) ? $parts : [] as $part ) {
			if ( is_string( $part ) && preg_match( '/^[a-z]+$/', $part ) ) {
				$types[$part] = $part;
			}
		}

		return array_values( $types );
	}

	/**
	 * @param mixed $value A list, or the IDs of pages that are split by | or a comma or are on their own lines.
	 * @return list<int>
	 */
	private static function readPageIds( mixed $value ): array {
		$parts = is_string( $value ) ? preg_split( '/[|,\s]+/', $value, -1, PREG_SPLIT_NO_EMPTY ) : $value;
		$ids = [];
		foreach ( is_array( $parts ) ? $parts : [] as $part ) {
			if ( ( is_int( $part ) || ( is_string( $part ) && preg_match( '/^\d+$/', $part ) ) ) && (int)$part > 0 ) {
				$ids[(int)$part] = (int)$part;
			}
		}

		return array_values( $ids );
	}

	/** @param mixed $value An address that starts with http or https, as anything else is left out. */
	private static function readAddress( mixed $value ): string {
		$address = is_string( $value ) ? trim( $value ) : '';
		$valid = strlen( $address ) <= self::MAX_ADDRESS_LENGTH &&
			preg_match( '#^https?://[^\s/?\#]+\S*$#i', $address ) === 1;

		return $valid ? $address : '';
	}

	public function toJson(): string {
		return json_encode( $this->toArray(), JSON_THROW_ON_ERROR );
	}

	/** @return list<string> The names of the options that are on. */
	public function getEnabled(): array {
		return array_keys( array_filter(
			$this->toArray(),
			static fn ( mixed $value ): bool => $value === true
		) );
	}

	/**
	 * Turns off every option that is not on in the allowed ones.
	 *
	 * @param array<string, mixed> $allowed Whether each option can be used, by name.
	 */
	public function limitTo( array $allowed ): self {
		$limited = [];
		foreach ( $this->toArray() as $name => $value ) {
			$off = match ( true ) {
				is_array( $value ) => [],
				is_string( $value ) => '',
				default => false,
			};
			$limited[$name] = (bool)( $allowed[$name] ?? false ) ? $value : $off;
		}

		return self::fromArray( $limited );
	}
}
