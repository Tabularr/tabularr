#!/usr/bin/env bash
#
# Runs every check of a built runtime that needs no signature and no package, on the machine that
# built it, and writes each check's output and its verdict to a log.
#
# Usage:
#   .github/ci/runtime-checks.sh FRANKENPHP LOG
#
# The checks are the build gates of docs/PACKAGING.md "The runtime" that a runtime runs on its own:
# its version, build-info, and modules; check-runtime-extensions.php with every suggested extension;
# check-update-keys.php; check-php-cli-argv.php; check-ffi.php on Linux; and the Mercure hub, which
# bin/render-caddyfile.php renders for a scratch data root and `frankenphp validate` reads. The app's
# Composer packages are installed for the render with the runtime itself and composer.phar, pinned
# by the recipe. tools/runtime-reach.php then writes what a PHP advisory may reach.
#
# Every check runs even after one fails, so the log is whole, and the script exits 1 when any
# failed. The last line of the log counts them.

set -uo pipefail

FRANKENPHP="${1:-}"
LOG="${2:-}"
[ -n "$FRANKENPHP" ] && [ -n "$LOG" ] || {
    echo "usage: runtime-checks.sh FRANKENPHP LOG" >&2
    exit 2
}
[ -x "$FRANKENPHP" ] || {
    echo "[runtime-checks] error: no runtime at $FRANKENPHP" >&2
    exit 1
}

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd -P)"
SCRATCH="$(mktemp -d "${RUNNER_TEMP:-/tmp}/runtime-checks.XXXXXX")"
trap 'rm -rf "$SCRATCH"' EXIT
export PHPRC="$ROOT/deploy/php.posix.ini"
: > "$LOG"
PASSED=0
FAILED=0

# Runs the command after the name, appends its output to the log, and records a pass or a failure.
check() {
    local name="$1" status=0
    shift
    {
        echo
        echo "== $name"
        echo "\$ $*"
    } >> "$LOG"
    "$@" >> "$LOG" 2>&1 || status=$?
    if [ "$status" -eq 0 ]; then
        PASSED=$((PASSED + 1))
        echo "PASS $name" | tee -a "$LOG" >&2
    else
        FAILED=$((FAILED + 1))
        echo "FAIL $name (exit $status)" | tee -a "$LOG" >&2
    fi
}

php_cli() { "$FRANKENPHP" php-cli "$@"; }

# composer.phar by the recipe's URL and SHA-256, as frankenphp-build.php fetches it.
composer_install() {
    local url sha
    url="$(sed -n '/"composer": {/,/}/s/^ *"url": "\(.*\)",\{0,1\}$/\1/p' "$ROOT/deploy/linux/frankenphp-build.json")"
    sha="$(sed -n '/"composer": {/,/}/s/^ *"sha256": "\([0-9a-f]\{64\}\)",\{0,1\}$/\1/p' "$ROOT/deploy/linux/frankenphp-build.json")"
    [ -n "$url" ] && [ -n "$sha" ] || { echo "the recipe names no composer URL and SHA-256"; return 1; }
    curl -fsSL --proto '=https' -o "$SCRATCH/composer.phar" "$url" || return 1
    # Linux has sha256sum and macOS shasum, which a Debian without Perl's Digest::SHA lacks.
    if command -v sha256sum >/dev/null; then
        echo "$sha  $SCRATCH/composer.phar" | sha256sum -c - || return 1
    else
        echo "$sha  $SCRATCH/composer.phar" | shasum -a 256 -c - || return 1
    fi
    (cd "$ROOT" && COMPOSER_ALLOW_SUPERUSER=0 php_cli "$SCRATCH/composer.phar" install --no-dev --no-interaction --no-progress --no-scripts)
}

# A scratch data root, provisioned and rendered, whose Caddyfile the runtime itself reads.
mercure_hub() {
    local data="$SCRATCH/data" caddyfile
    mkdir -p "$data"
    TABULARR_DATA_DIR="$data" php_cli "$ROOT/bin/provision.php" || return 1
    TABULARR_DATA_DIR="$data" php_cli "$ROOT/bin/render-caddyfile.php" --write --details "--frankenphp=$FRANKENPHP" || return 1
    caddyfile="$(find "$data" -name Caddyfile -type f | head -n 1)"
    [ -n "$caddyfile" ] || { echo "the render wrote no Caddyfile"; return 1; }
    grep -q 'mercure' "$caddyfile" || { echo "the Caddyfile holds no mercure block"; return 1; }
    "$FRANKENPHP" validate --config "$caddyfile" --adapter caddyfile
}

mercure_one() {
    "$FRANKENPHP" build-info | grep -E '^dep[[:space:]]+github.com/dunglas/mercure/caddy[[:space:]]+v1\.'
}

{
    echo "runtime: $FRANKENPHP"
    echo "sha256: $(shasum -a 256 "$FRANKENPHP" | cut -d' ' -f1)"
    echo "machine: $(uname -srm)"
    echo "commit: ${GITHUB_SHA:-$(git -C "$ROOT" rev-parse HEAD 2>/dev/null || echo unknown)}"
    echo "PHPRC: $PHPRC"
} >> "$LOG"

check "frankenphp version" "$FRANKENPHP" version
check "frankenphp build-info" "$FRANKENPHP" build-info
check "frankenphp list-modules" "$FRANKENPHP" list-modules
check "Mercure is 1.x" mercure_one
check "extensions, with every suggested one" php_cli "$ROOT/deploy/check-runtime-extensions.php" --with-suggested=all
check "update feed keys and signature check" php_cli "$ROOT/deploy/check-update-keys.php"
check "php-cli passes a script its arguments in place" php_cli "$ROOT/deploy/linux/check-php-cli-argv.php" first second
check "a php-cli signal handler survives SIGINT and SIGTERM" php_cli "$ROOT/deploy/linux/check-php-cli-signals.php" "$FRANKENPHP"
if [ "$(uname -s)" = Linux ]; then
    check "FFI binds malloc_trim" php_cli "$ROOT/deploy/linux/check-ffi.php"
fi
check "Composer packages for the render" composer_install
check "Mercure hub renders and validates" mercure_hub
check "advisory reach" php_cli "$ROOT/tools/runtime-reach.php"

echo "checks: $PASSED passed, $FAILED failed" | tee -a "$LOG" >&2
[ "$FAILED" -eq 0 ]
