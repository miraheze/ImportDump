<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** The parts of an import that can be brought up to date, each by the time of the newest thing that was read. */
enum RemoteSyncKind: string {

	/** Set when a request has emptied the wiki that it imports into, so that it does so once. */
	case Cleared = 'cleared';
	case FileCheck = 'filecheck';
	case Files = 'files';
	case LogCheck = 'logcheck';
	case Logs = 'logs';
	case Replay = 'replay';
	case RevisionCheck = 'revisioncheck';
	case Revisions = 'revisions';
}
