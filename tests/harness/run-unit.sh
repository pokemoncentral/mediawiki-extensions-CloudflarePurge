#!/usr/bin/env bash
# Build the unit-test image and run composer install + lint + phpcs + phpunit
# entirely inside a PHP 8.4 container (the dev box has no PHP).
set -euo pipefail

here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
root="$(cd "$here/../.." && pwd)"

docker build -f "$here/Dockerfile.unit" -t cfpurge-unit "$here"
docker run --rm -v "$root":/ext -w /ext cfpurge-unit \
	bash -lc "composer install --no-interaction --no-progress && composer test"
