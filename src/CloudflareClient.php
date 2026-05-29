<?php
/**
 * This file is part of the CloudflarePurge extension for MediaWiki.
 *
 * @file
 * @license GPL-2.0-or-later
 */

declare( strict_types=1 );

namespace MediaWiki\Extension\CloudflarePurge;

use MediaWiki\Config\Config;
use MediaWiki\Http\HttpRequestFactory;
use Psr\Log\LoggerInterface;

/**
 * Sends `purge_cache` requests to the Cloudflare API.
 *
 * Best-effort by design: every failure is logged (and so reaches Sentry via the
 * 'CloudflarePurge' channel) and surfaced as a `false` return so the job queue
 * can retry, but nothing here throws. Worst-case staleness is bounded by the
 * edge TTL + stale-while-revalidate tail.
 */
class CloudflareClient {

	/** @var int Per-request timeout in seconds. */
	private const TIMEOUT = 5;

	public function __construct(
		private readonly HttpRequestFactory $httpRequestFactory,
		private readonly Config $config,
		private readonly LoggerInterface $logger
	) {
	}

	/**
	 * Purge the given targets from the Cloudflare edge cache.
	 *
	 * @param string[] $htmlUrls Canonical HTML page URLs (device-split at edge).
	 * @param string[] $files Exact media URLs (originals).
	 * @param string[] $prefixes Media path prefixes (e.g. a thumbnail directory).
	 * @return bool True if every request (or a dry run) succeeded.
	 */
	public function purge( array $htmlUrls, array $files = [], array $prefixes = [] ): bool {
		if ( !$this->config->get( 'CloudflarePurgeEnabled' ) ) {
			return true;
		}

		$expander = new PurgeUrlExpander(
			PurgeMode::fromConfig( (string)$this->config->get( 'CloudflarePurgeHtmlMode' ) ),
			array_map( 'strval', (array)$this->config->get( 'CloudflarePurgeDeviceTypes' ) ),
			array_map( 'strval', (array)$this->config->get( 'CloudflarePurgeAllowedHosts' ) ),
			(int)$this->config->get( 'CloudflarePurgeMaxBatch' )
		);

		$bodies = $expander->buildBodies( $htmlUrls, $files, $prefixes );
		if ( $bodies === [] ) {
			return true;
		}

		$dryRun = (bool)$this->config->get( 'CloudflarePurgeDryRun' );
		$ok = true;
		foreach ( $bodies as $body ) {
			if ( !$this->send( $body, $dryRun ) ) {
				$ok = false;
			}
		}
		return $ok;
	}

	/**
	 * POST a single purge_cache body, applying the soft-failure trap.
	 *
	 * @param array<string,list<mixed>> $body
	 * @param bool $dryRun
	 * @return bool
	 */
	private function send( array $body, bool $dryRun ): bool {
		$zoneId = (string)$this->config->get( 'CloudflarePurgeZoneId' );
		$token = (string)$this->config->get( 'CloudflarePurgeApiToken' );
		$apiBase = rtrim( (string)$this->config->get( 'CloudflarePurgeApiBase' ), '/' );
		$url = "$apiBase/zones/$zoneId/purge_cache";

		$json = json_encode( $body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES );

		if ( $dryRun ) {
			$this->logger->info( 'CloudflarePurge dry run: would POST {url} {body}', [
				'url' => $url,
				'body' => $json,
			] );
			return true;
		}

		if ( $zoneId === '' || $token === '' ) {
			$this->logger->error( 'CloudflarePurge misconfigured: missing zone id or API token' );
			return false;
		}

		$request = $this->httpRequestFactory->create(
			$url,
			[
				'method' => 'POST',
				'postData' => $json,
				'timeout' => self::TIMEOUT,
			],
			__METHOD__
		);
		$request->setHeader( 'Authorization', "Bearer $token" );
		$request->setHeader( 'Content-Type', 'application/json' );

		$status = $request->execute();
		$code = $request->getStatus();
		if ( !$status->isOK() || $code < 200 || $code >= 300 ) {
			$this->logger->error( 'CloudflarePurge HTTP failure: {code} {body}', [
				'code' => $code,
				'body' => $request->getContent(),
			] );
			return false;
		}

		// Soft-failure trap: Cloudflare can answer HTTP 200 with
		// {"success":false} (e.g. an invalid token or a rejected entry).
		$content = $request->getContent();
		if ( !json_validate( $content ) ) {
			$this->logger->error( 'CloudflarePurge non-JSON response body: {body}', [
				'body' => $content,
			] );
			return false;
		}
		$decoded = json_decode( $content, true );
		if ( !is_array( $decoded ) || ( $decoded['success'] ?? null ) !== true ) {
			$this->logger->error( 'CloudflarePurge soft failure: {body}', [
				'body' => $content,
			] );
			return false;
		}

		return true;
	}
}
