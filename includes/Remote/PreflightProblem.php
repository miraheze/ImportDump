<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

final readonly class PreflightProblem {

	/**
	 * @param PreflightProblemKind $kind What is wrong.
	 * @param list<int|string> $params The parameters of the message that explains it.
	 */
	public function __construct(
		public PreflightProblemKind $kind,
		public array $params,
	) {
	}
}
