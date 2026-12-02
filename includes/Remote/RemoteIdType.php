<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Remote;

/** The kinds of things that have an ID on the wiki that is imported and another one on the target wiki. */
enum RemoteIdType: string {

	case AbuseFilter = 'abusefilter';
	case Archive = 'archive';
	case File = 'file';
	case Log = 'log';
	case Page = 'page';
	case Revision = 'revision';
	case User = 'user';
}
