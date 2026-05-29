<?php
/**
 * Service wiring for the CloudflarePurge extension.
 *
 * @file
 * @license GPL-2.0-or-later
 */

declare( strict_types=1 );

use MediaWiki\Extension\CloudflarePurge\CloudflareClient;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;

// PHP unit tests cover the building blocks directly; this file only wires them.
return [
	'CloudflarePurge.Client' => static function ( MediaWikiServices $services ): CloudflareClient {
		return new CloudflareClient(
			$services->getHttpRequestFactory(),
			$services->getMainConfig(),
			LoggerFactory::getInstance( 'CloudflarePurge' )
		);
	},
];
