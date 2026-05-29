#!/usr/bin/env bash
# End-to-end integration test for the CloudflarePurge extension against a real
# MediaWiki 1.43 + MariaDB, with a mock Cloudflare endpoint recording purges.
#
# Proves: the extension loads in real MW 1.43 (extension.json, hook signatures,
# service wiring and Job DI all valid), that each lifecycle event purges ONLY the
# changed entity (the no-fan-out guarantee), and that dry-run sends nothing.
#
# Usage: tests/harness/run-integration.sh        (tears the stack down at the end)
#        KEEP=1 tests/harness/run-integration.sh  (leave the stack running)
set -uo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$here"

MOCK_PORT=8099
COMPOSE=(docker compose)
PASS=0
FAIL=0

say()  { printf '\n\033[1;36m== %s\033[0m\n' "$*"; }
pass() { printf '  \033[32mPASS\033[0m %s\n' "$*"; PASS=$((PASS + 1)); }
fail() { printf '  \033[31mFAIL\033[0m %s\n' "$*"; FAIL=$((FAIL + 1)); }

cleanup() {
	if [ "${KEEP:-0}" != "1" ]; then
		say "Tearing down"
		"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
	else
		echo "KEEP=1 set; leaving the stack up."
	fi
}
trap cleanup EXIT

# Run a MediaWiki maintenance script (by name) inside the mediawiki container.
mw()   { "${COMPOSE[@]}" exec -T mediawiki php maintenance/run.php "$@"; }
# Run an arbitrary command inside the mediawiki container.
mwsh() { "${COMPOSE[@]}" exec -T mediawiki bash -c "$*"; }

dump()  { curl -fsS "http://localhost:${MOCK_PORT}/__dump"; }
reset() { curl -fsS "http://localhost:${MOCK_PORT}/__reset" >/dev/null; }
count() { dump | grep -o "$1" | wc -l | tr -d ' '; }

has()    { if dump | grep -q "$1"; then pass "$2"; else fail "$2 (missing '$1')"; fi; }
hasnt()  { if dump | grep -q "$1"; then fail "$2 (unexpectedly found '$1')"; else pass "$2"; fi; }

# Assert every purged HTML URL came in all three device variants. getUrls()
# may return several canonical URL forms per page, so we check the variants are
# balanced rather than expecting an exact count.
device_balanced() {
	local d m t
	d=$(dump | grep -o '"CF-Device-Type":"desktop"' | wc -l | tr -d ' ')
	m=$(dump | grep -o '"CF-Device-Type":"mobile"'  | wc -l | tr -d ' ')
	t=$(dump | grep -o '"CF-Device-Type":"tablet"'  | wc -l | tr -d ' ')
	if [ "$d" -ge 1 ] && [ "$d" = "$m" ] && [ "$m" = "$t" ]; then
		pass "device-triple balanced (desktop=$d mobile=$m tablet=$t)"
	else
		fail "device-triple imbalance (desktop=$d mobile=$m tablet=$t)"
	fi
}

# ---------------------------------------------------------------------------
say "Bringing up db + mock-cf + mediawiki"
"${COMPOSE[@]}" down -v >/dev/null 2>&1 || true
"${COMPOSE[@]}" up -d --wait

say "Installing MediaWiki 1.43"
mwsh "php maintenance/install.php \
	--dbserver=db --dbname=my_wiki --dbuser=wikiuser --dbpass=wikipass \
	--server='http://wiki.test' --scriptpath='' \
	--pass=Admin12345 TestWiki Admin" \
	|| { echo 'install failed'; exit 1; }

say "Loading the extension"
mwsh "cat /cfpurge/LocalSettings.append.php >> LocalSettings.php"
mw update --quick >/dev/null || { echo 'update.php failed (extension likely failed to load)'; exit 1; }
pass "extension.json + hooks + services + Job class load without fatal"

say "Seeding base content (template transcluded by two pages)"
mwsh "echo 'shared content' | php maintenance/run.php edit --user Admin --summary seed 'Template:Shared'"
mwsh "echo '{{Shared}} alpha' | php maintenance/run.php edit --user Admin --summary seed 'PageAlpha'"
mwsh "echo '{{Shared}} beta'  | php maintenance/run.php edit --user Admin --summary seed 'PageBeta'"
mw runJobs --quiet >/dev/null
reset

# ---------------------------------------------------------------------------
say "Test: editing a hot template purges ONLY the template (no fan-out)"
mwsh "echo 'shared content v2' | php maintenance/run.php edit --user Admin --summary tweak 'Template:Shared'"
mw runJobs --quiet >/dev/null
has   "Shared"    "template page itself is purged"
hasnt "PageAlpha" "transcluding PageAlpha is NOT purged"
hasnt "PageBeta"  "transcluding PageBeta is NOT purged"
device_balanced
reset

say "Test: editing an article purges that article's URLs"
mwsh "echo 'hello' | php maintenance/run.php edit --user Admin --summary create 'ArticleOne'"
mw runJobs --quiet >/dev/null; reset
mwsh "echo 'hello v2' | php maintenance/run.php edit --user Admin --summary edit 'ArticleOne'"
mw runJobs --quiet >/dev/null
has "ArticleOne" "edited article is purged"
device_balanced
reset

say "Test: moving a page purges both old and new titles"
mwsh "echo 'ArticleOne|ArticleTwo' | php maintenance/run.php moveBatch -u Admin -r 'move test'"
mw runJobs --quiet >/dev/null
has "ArticleOne" "old title purged"
has "ArticleTwo" "new title purged"
reset

say "Test: deleting a page purges it"
mwsh "echo 'PageBeta' | php maintenance/run.php deleteBatch -u Admin -r 'delete test'"
mw runJobs --quiet >/dev/null
has "PageBeta" "deleted page purged"
reset

say "Test: uploading a file purges the original, thumbnail prefix and File: page"
mwsh "php -r 'imagepng(imagecreatetruecolor(4,4), \"/tmp/test.png\");'"
mwsh "MW_INSTALL_PATH=/var/www/html php /cfpurge/scripts/DoUpload.php /tmp/test.png Test.png --user Admin" \
	&& {
		mw runJobs --quiet >/dev/null
		has '"prefixes"' "thumbnail directory purged as a prefix"
		has 'media.test' "original media file purged on the media host"
		has 'Test.png'   "File: description page purged"
	} || fail "file upload step errored (see output above)"
reset

say "Test: dry-run sends nothing to Cloudflare"
mwsh "echo '\$wgCloudflarePurgeDryRun = true;' >> LocalSettings.php"
mwsh "echo 'dry' | php maintenance/run.php edit --user Admin --summary dry 'ArticleTwo'"
mw runJobs --quiet >/dev/null
if [ -z "$(dump)" ]; then pass "no Cloudflare POST recorded in dry-run"; else fail "dry-run unexpectedly posted: $(dump)"; fi

# ---------------------------------------------------------------------------
say "Summary: ${PASS} passed, ${FAIL} failed"
[ "$FAIL" = "0" ]
