<?php
/**
 * This file is part of the CloudflarePurge extension for MediaWiki.
 *
 * @file
 * @license GPL-2.0-or-later
 */

declare( strict_types=1 );

namespace MediaWiki\Extension\CloudflarePurge;

/**
 * Turns a set of changed-entity URLs into ready-to-send Cloudflare
 * `purge_cache` request bodies.
 *
 * This class is intentionally free of any MediaWiki dependency so the purge
 * arithmetic — device expansion, host allow-listing, de-duplication and the
 * 30-entry batching — can be unit tested in isolation.
 */
class PurgeUrlExpander {

	/**
	 * @param PurgeMode $mode How HTML page URLs are purged.
	 * @param string[] $deviceTypes CF-Device-Type values for device-triple mode.
	 * @param string[] $allowedHosts Hosts allowed to be sent to Cloudflare.
	 * @param int $maxBatch Maximum entries per purge_cache request.
	 */
	public function __construct(
		private readonly PurgeMode $mode,
		private readonly array $deviceTypes,
		private readonly array $allowedHosts,
		private readonly int $maxBatch
	) {
	}

	/**
	 * Build the list of Cloudflare `purge_cache` request bodies.
	 *
	 * Each returned element is one request body containing exactly one of
	 * `files`, `prefixes` or `hosts`, never more (Cloudflare rejects mixed
	 * bodies). HTML URLs are device-split at the edge so they are expanded per
	 * device type; media URLs are not device-split so they are sent verbatim.
	 *
	 * @param string[] $htmlUrls Canonical HTML page URLs.
	 * @param string[] $files Exact media URLs (originals).
	 * @param string[] $prefixes Media path prefixes (e.g. a thumbnail directory).
	 * @return array<int,array<string,list<mixed>>> One purge_cache body per element.
	 */
	public function buildBodies( array $htmlUrls, array $files = [], array $prefixes = [] ): array {
		$fileEntries = [];
		$prefixEntries = [];
		$hostEntries = [];

		foreach ( $this->filterAllowed( $htmlUrls ) as $url ) {
			switch ( $this->mode ) {
				case PurgeMode::DeviceTriple:
					foreach ( $this->deviceTypes as $device ) {
						$fileEntries[] = [
							'url' => $url,
							'headers' => [ 'CF-Device-Type' => $device ],
						];
					}
					break;
				case PurgeMode::Prefix:
					$prefixEntries[] = $url;
					break;
				case PurgeMode::Hostname:
					$host = $this->hostOf( $url );
					if ( $host !== null ) {
						$hostEntries[] = $host;
					}
					break;
			}
		}

		// Media originals are exact URLs and are never split by device type.
		foreach ( $this->filterAllowed( $files ) as $url ) {
			$fileEntries[] = $url;
		}
		// A single prefix purge of the thumbnail directory clears every size.
		foreach ( $this->filterAllowed( $prefixes ) as $prefix ) {
			$prefixEntries[] = $prefix;
		}

		$bodies = [];
		foreach ( $this->chunk( $this->dedupe( $fileEntries ) ) as $chunk ) {
			$bodies[] = [ 'files' => $chunk ];
		}
		foreach ( $this->chunk( $this->dedupe( $prefixEntries ) ) as $chunk ) {
			$bodies[] = [ 'prefixes' => $chunk ];
		}
		foreach ( $this->chunk( $this->dedupe( $hostEntries ) ) as $chunk ) {
			$bodies[] = [ 'hosts' => $chunk ];
		}

		return $bodies;
	}

	/**
	 * Drop any URL whose host is not on the allow-list.
	 *
	 * @param string[] $urls
	 * @return string[]
	 */
	private function filterAllowed( array $urls ): array {
		$out = [];
		foreach ( $urls as $url ) {
			$host = $this->hostOf( $url );
			if ( $host !== null && in_array( $host, $this->allowedHosts, true ) ) {
				$out[] = $url;
			}
		}
		return $out;
	}

	/**
	 * @param string $url
	 * @return string|null The host component, or null if it cannot be parsed.
	 */
	private function hostOf( string $url ): ?string {
		$host = parse_url( $url, PHP_URL_HOST );
		return is_string( $host ) ? $host : null;
	}

	/**
	 * De-duplicate a list of string or array entries, preserving order.
	 *
	 * @param list<mixed> $entries
	 * @return list<mixed>
	 */
	private function dedupe( array $entries ): array {
		$seen = [];
		$out = [];
		foreach ( $entries as $entry ) {
			$key = is_string( $entry )
				? $entry
				: json_encode( $entry, JSON_THROW_ON_ERROR );
			if ( !isset( $seen[$key] ) ) {
				$seen[$key] = true;
				$out[] = $entry;
			}
		}
		return $out;
	}

	/**
	 * Split entries into Cloudflare-sized batches.
	 *
	 * @param list<mixed> $entries
	 * @return array<int,list<mixed>>
	 */
	private function chunk( array $entries ): array {
		if ( $entries === [] ) {
			return [];
		}
		return array_chunk( $entries, max( 1, $this->maxBatch ) );
	}
}
