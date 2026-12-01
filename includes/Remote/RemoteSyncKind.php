<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** The parts of an import that can be brought up to date, each by the time of the newest thing that was read. */
enum RemoteSyncKind: string {

	case Files = 'files';
	case Logs = 'logs';
	case Revisions = 'revisions';
}
