<?php
/**
 * This file is part of the CloudflarePurge extension for MediaWiki.
 *
 * @file
 * @license MIT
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
					$prefix = $this->toPrefix( $url );
					if ( $prefix !== null ) {
						$prefixEntries[] = $prefix;
					}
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
			$schemeless = $this->toPrefix( $prefix );
			if ( $schemeless !== null ) {
				$prefixEntries[] = $schemeless;
			}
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
	 * Convert a full URL into a Cloudflare cache-purge prefix: host (with port,
	 * if any) plus path, and nothing else. Cloudflare rejects a `prefixes`
	 * entry that carries a URI scheme — "URI schemes must not be provided"
	 * (API error 1119) — whereas `files` entries require the full URL. Any
	 * query string or fragment is dropped: a prefix match is purely path-based.
	 *
	 * @param string $url
	 * @return string|null The scheme-less prefix, or null if no host can be parsed.
	 */
	private function toPrefix( string $url ): ?string {
		$parts = parse_url( $url );
		$host = $parts['host'] ?? null;
		if ( !is_string( $host ) || $host === '' ) {
			return null;
		}
		$port = isset( $parts['port'] ) ? ':' . $parts['port'] : '';
		$path = is_string( $parts['path'] ?? null ) ? $parts['path'] : '';
		return $host . $port . $path;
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
