# CloudflarePurge

A MediaWiki extension (1.43+, PHP 8.4+) that purges the Cloudflare edge cache
when content changes — non-blocking, via the job queue, and scoped so it can
never trigger a revalidation stampede.

## What it purges

On each of these events the extension enqueues a job that purges **only the
entity that actually changed**:

| Event | Hook | Purged |
| --- | --- | --- |
| Page saved | `PageSaveComplete` | the edited page |
| Page moved | `PageMoveComplete` | old title + new title |
| Page deleted | `PageDeleteComplete` | the deleted page |
| Page undeleted | `PageUndeleteComplete` | the restored page |
| Manual purge (`?action=purge`) | `ArticlePurge` | the page |
| File (re)uploaded | `UploadComplete` | original + thumbnail prefix + `File:` page |
| File deleted | `FileDeleteComplete` | original + thumbnail prefix + `File:` page |
| File undeleted | `FileUndeleteComplete` | original + thumbnail prefix + `File:` page |

### Deliberately no fan-out

When a template or Lua module is edited, the extension does **not** purge the
thousands of pages that transclude it. A mass purge of a hot template would
trigger a revalidation stampede against the app servers. Dependent pages instead
expire naturally over the edge TTL + stale-while-revalidate window. The only
eager purges are for the changed page itself and for media (bucket-served, so no
fan-out concern).

### HTML is purged per device type

Cloudflare splits the HTML cache by device type (`cache_by_device_type`), so a
single URL has three edge variants. In the default `device-triple` mode each
HTML URL is purged once per `CF-Device-Type` (`desktop`, `mobile`, `tablet`)
using exact single-file purges with the `CF-Device-Type` header.

### Media is purged exactly + by prefix

A re-uploaded image purges the original URL exactly and the whole thumbnail
directory via a **prefix purge** (one entry clears every rendered size).

## Configuration

Set these in `LocalSettings.php` (defaults shown):

```php
wfLoadExtension( 'CloudflarePurge' );

$wgCloudflarePurgeEnabled      = false;            // master switch
$wgCloudflarePurgeDryRun       = true;             // log instead of calling the API
$wgCloudflarePurgeZoneId       = '';               // Cloudflare zone id
$wgCloudflarePurgeApiToken     = '';               // token with "Zone > Cache Purge"
$wgCloudflarePurgeApiBase      = 'https://api.cloudflare.com/client/v4';
$wgCloudflarePurgeHtmlMode     = 'device-triple';  // device-triple | prefix | hostname
$wgCloudflarePurgeDeviceTypes  = [ 'desktop', 'mobile', 'tablet' ];
$wgCloudflarePurgeAllowedHosts = [ 'wiki.pokemoncentral.it', 'media.pokemoncentral.it' ];
$wgCloudflarePurgeMaxBatch     = 30;               // Cloudflare caps entries per request at 30
```

Pull the secrets from the environment rather than hard-coding them:

```php
$wgCloudflarePurgeZoneId   = getenv( 'CLOUDFLARE_ZONE_ID' ) ?: '';
$wgCloudflarePurgeApiToken = getenv( 'CLOUDFLARE_API_TOKEN' ) ?: '';
```

The token only needs the **Zone › Cache Purge** permission (the same token
`pcwbot`'s `/svuota` command uses).

## Failure handling

Best-effort by design. Every failure (HTTP error or a Cloudflare soft failure —
HTTP 200 with `success:false`) is logged on the `CloudflarePurge` channel, which
reaches Sentry. Failed jobs return `false` so the queue retries them, but nothing
blocks the web request, and worst-case staleness is bounded by the edge TTL +
stale-while-revalidate tail.

## Architecture

```
hook (web request)  ──lazyPush──▶  job queue  ──jobrunner──▶  PurgeJob ──▶ CloudflareClient ──▶ Cloudflare API
PurgeHooks                          (deferred,                          PurgeUrlExpander
 computes the changed               non-blocking)                       (device expansion,
 entity's URLs only)                                                     host allow-list,
                                                                         de-dup, 30-batching)
```

- `PurgeHooks` — one handler implementing all eight hook interfaces; computes a
  single page's URLs with `HtmlCacheUpdater::getUrls()` (no backlink traversal).
- `PurgeJob` — `Job` run by the jobrunner; calls the client.
- `CloudflareClient` — builds and sends the `purge_cache` requests.
- `PurgeUrlExpander` — pure, dependency-free purge arithmetic (unit tested).

## Testing

No PHP is required on the host; both suites run in Docker.

### Unit tests + linters

```bash
tests/harness/run-unit.sh
```

Builds a PHP 8.4 container and runs `composer install` + `parallel-lint` +
`phpcs` (MediaWiki coding standards) + PHPUnit. The unit suite covers
`PurgeMode` and the full `PurgeUrlExpander` (device expansion, host allow-list,
de-duplication, 30-entry batching, prefix/hostname modes).

### Integration tests

```bash
tests/harness/run-integration.sh          # tears the stack down afterwards
KEEP=1 tests/harness/run-integration.sh   # leave it running for inspection
```

Spins up the **real production wiki image** (`ghcr.io/pokemoncentral/wiki-docker-image`,
PHP 8.4-fpm / MediaWiki 1.43.8), MariaDB, and a mock Cloudflare endpoint that
records every purge request. It then drives real edits/moves/deletes/uploads
through the maintenance CLI and asserts that:

- the extension loads on the production runtime (manifest, hooks, service wiring,
  job DI all valid);
- editing a hot template purges **only** the template, not its transcluders;
- each lifecycle event purges the right entity with three device variants;
- media uploads purge the original, the thumbnail prefix and the `File:` page;
- dry-run sends nothing.

Override the image under test with `CFPURGE_MW_IMAGE=… tests/harness/run-integration.sh`.

## Deployment note

This repository builds and tests the extension only. Wiring it into the cluster
(mounting it into the image, setting the secrets, and raising `$wgCdnMaxAge`) is
a separate, deliberate step.
