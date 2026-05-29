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
 * Strategy for purging HTML page URLs from Cloudflare.
 *
 * Media (bucket) URLs are unaffected by this mode: only HTML is split by
 * device type in the zone's cache key, so only HTML needs a strategy choice.
 */
enum PurgeMode: string {
	/**
	 * One exact single-file purge per CF-Device-Type variant. Clears every
	 * device variant of the exact URL with no collateral. Default, because the
	 * zone caches HTML by device type and a plain single-file purge would leave
	 * the other variants hot.
	 */
	case DeviceTriple = 'device-triple';

	/**
	 * Purge by URL prefix. One call clears all device variants (prefix purges
	 * ignore the device-type cache key) but also evicts sibling URLs sharing
	 * the prefix, so it can over-purge. Escape hatch only.
	 */
	case Prefix = 'prefix';

	/**
	 * Purge by hostname. Clears the whole host. Escape hatch only.
	 */
	case Hostname = 'hostname';

	/**
	 * Resolve a config string to a mode, falling back to the safe default for
	 * unknown values rather than throwing on a typo in LocalSettings.
	 *
	 * @param string $value
	 * @return self
	 */
	public static function fromConfig( string $value ): self {
		return self::tryFrom( $value ) ?? self::DeviceTriple;
	}
}
