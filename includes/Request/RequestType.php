<?php

declare( strict_types = 1 );

namespace Miraheze\RequestImport\Request;

enum RequestType: string {

	case Images = 'images';
	case Remote = 'remote';
	case Xml = 'xml';
}
