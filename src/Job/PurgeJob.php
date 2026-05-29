<?php
/**
 * This file is part of the CloudflarePurge extension for MediaWiki.
 *
 * @file
 * @license GPL-2.0-or-later
 */

declare( strict_types=1 );

namespace MediaWiki\Extension\CloudflarePurge\Job;

use Job;
use MediaWiki\Extension\CloudflarePurge\CloudflareClient;

/**
 * Job that performs the actual (non-blocking, out-of-request) Cloudflare purge.
 *
 * Registered with `needsPage: false`, so the JobFactory constructs it as
 * `new PurgeJob( array $params, CloudflareClient $client )` — the params first,
 * then the wired service (mirroring core's ParsoidCachePrewarmJob).
 */
class PurgeJob extends Job {

	/**
	 * @param array $params Job params: `htmlUrls`, `files`, `prefixes`.
	 * @param CloudflareClient $client
	 */
	public function __construct(
		array $params,
		private readonly CloudflareClient $client
	) {
		parent::__construct( 'cloudflarePurge', $params );
		// Collapse identical pending purges (same URLs) into one.
		$this->removeDuplicates = true;
	}

	/**
	 * @inheritDoc
	 */
	public function run(): bool {
		$ok = $this->client->purge(
			$this->paramAsStrings( 'htmlUrls' ),
			$this->paramAsStrings( 'files' ),
			$this->paramAsStrings( 'prefixes' )
		);
		if ( !$ok ) {
			$this->setLastError( 'CloudflarePurge: one or more purge requests failed' );
		}
		return $ok;
	}

	/**
	 * Read a job param as a clean list of strings.
	 *
	 * @param string $key
	 * @return string[]
	 */
	private function paramAsStrings( string $key ): array {
		$value = $this->params[$key] ?? [];
		if ( !is_array( $value ) ) {
			return [];
		}
		return array_values( array_map( 'strval', $value ) );
	}
}
