<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Notices;

/** What the person who views the request is to it. */
enum NoticeRole {

	case Handler;
	case Requester;
	case Viewer;
}
