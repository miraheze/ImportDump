<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

use function array_filter;
use function array_keys;
use function is_array;
use function json_decode;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/** The extra content that a request of a wiki from its address asks to import. */
final readonly class RemoteImportOptions {

	/** The names of the options, which are also the keys of the setting that says which are allowed. */
	public const array NAMES = [
		'abusefilters',
		'deleted',
		'interwiki',
		'logs',
		'preserveids',
		'protections',
	];

	public function __construct(
		public bool $abuseFilters,
		public bool $deleted,
		public bool $interwiki,
		public bool $logs,
		public bool $preserveIds,
		public bool $protections,
	) {
	}

	/** No extra content, which is what a request gets when nothing else is allowed. */
	public static function none(): self {
		return new self( false, false, false, false, false, false );
	}

	/** @param array<string, mixed> $values Whether each option is on, by name. A name that is left out is off. */
	public static function fromArray( array $values ): self {
		return new self(
			(bool)( $values['abusefilters'] ?? false ),
			(bool)( $values['deleted'] ?? false ),
			(bool)( $values['interwiki'] ?? false ),
			(bool)( $values['logs'] ?? false ),
			(bool)( $values['preserveids'] ?? false ),
			(bool)( $values['protections'] ?? false ),
		);
	}

	/** Reads what toJson made, and gives none of the options for anything else. */
	public static function fromJson( string $json ): self {
		$values = json_decode( $json, true );
		return is_array( $values ) ? self::fromArray( $values ) : self::none();
	}

	/** @return array<string, bool> */
	public function toArray(): array {
		return [
			'abusefilters' => $this->abuseFilters,
			'deleted' => $this->deleted,
			'interwiki' => $this->interwiki,
			'logs' => $this->logs,
			'preserveids' => $this->preserveIds,
			'protections' => $this->protections,
		];
	}

	public function toJson(): string {
		return json_encode( $this->toArray(), JSON_THROW_ON_ERROR );
	}

	/** @return list<string> The names of the options that are on. */
	public function getEnabled(): array {
		return array_keys( array_filter( $this->toArray() ) );
	}

	/**
	 * Turns off every option that is not on in the allowed ones.
	 *
	 * @param array<string, mixed> $allowed Whether each option can be used, by name.
	 */
	public function limitTo( array $allowed ): self {
		$limited = [];
		foreach ( $this->toArray() as $name => $enabled ) {
			$limited[$name] = $enabled && (bool)( $allowed[$name] ?? false );
		}

		return self::fromArray( $limited );
	}
}
