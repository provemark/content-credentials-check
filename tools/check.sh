#!/usr/bin/env bash
# Run every automatic check of this repository. Run before each commit.
#
#   1. php -l on PHP 8.3 (the ResourceSpace image), own PHP files
#   2. PHP_CodeSniffer, ResourceSpace Standard (phpcs.xml.dist)
#   3. PHPStan, level max (phpstan.neon.dist)
#   4. ShellCheck (Docker image koalaman/shellcheck:stable)
#   5. PHPUnit on the host PHP and on PHP 8.3 (the ResourceSpace image)
#   6. Shell tests (tests/**/*.test.sh)
#   7. With --integration: tests/integration/*.sh against the running
#      development ResourceSpace in docker/ (changes its state: plugin
#      activated and deactivated, a test user)
#   8. With --release: tests/release/*.sh, which build the release archive
#      and install it in a fresh ResourceSpace (a separate Compose project
#      on port 8081, removed afterwards); needs the development
#      installation running, for reference rows
#
# Each step reports its time; at the end, all steps by time, slowest first.
#
# Usage: tools/check.sh [--integration] [--release]   (or: composer check)

set -uo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root" || exit 1
image=docker-resourcespace
failed=()
times=()
started=$SECONDS

step() {
    local name="$1" start=$SECONDS took; shift
    echo "== $name"
    if "$@"; then
        took=$((SECONDS - start))
        echo "   ok ($took s)"
    else
        took=$((SECONDS - start))
        echo "   FAILED ($took s)"
        failed+=("$name")
    fi
    times+=("$took $name")
}

php_files() {
    git ls-files --cached --others --exclude-standard -- '*.php' \
        | grep -v '^plugin/[^/]*/vendor/'
}

shell_files() {
    git ls-files --cached --others --exclude-standard -- '*.sh'
}

lint_php83() {
    local out
    # shellcheck disable=SC2016 # $f is expanded by the shell in the container
    out="$(php_files | docker run --rm -i -v "$root":/app:ro -w /app --entrypoint sh "$image" \
        -c 'status=0; while read -r f; do php -l "$f" >/dev/null 2>/tmp/err || { cat /tmp/err; status=1; }; done; exit $status')"
    local status=$?
    [ -n "$out" ] && echo "$out"
    return $status
}

shellcheck_all() {
    # shellcheck disable=SC2046 # one argument per file is intended
    docker run --rm -v "$root":/mnt:ro -w /mnt koalaman/shellcheck:stable -x $(shell_files)
}

phpunit_php83() {
    docker run --rm -v "$root":/app:ro -w /app --entrypoint php "$image" \
        vendor/bin/phpunit --do-not-cache-result --no-progress
}

shell_tests() {
    local status=0 t
    for t in $(git ls-files --cached --others --exclude-standard -- '*.test.sh'); do
        bash "$t" >/dev/null || { echo "   $t failed"; status=1; }
    done
    return $status
}

step "php -l (PHP 8.3)" lint_php83
step "phpcs" vendor/bin/phpcs -q
step "phpstan" vendor/bin/phpstan analyse --no-progress --memory-limit=1G
step "shellcheck" shellcheck_all
step "phpunit (host PHP)" vendor/bin/phpunit --no-progress
step "phpunit (PHP 8.3)" phpunit_php83
step "shell tests" shell_tests
integration=no
release=no
for arg in "$@"; do
    case "$arg" in
        --integration) integration=yes ;;
        --release) release=yes ;;
        *) echo "unknown option: $arg" >&2; exit 2 ;;
    esac
done
if [ "$integration" = yes ]; then
    for t in tests/integration/*.sh; do
        step "integration: $(basename "$t")" bash "$t"
    done
fi
if [ "$release" = yes ]; then
    for t in tests/release/*.sh; do
        step "release: $(basename "$t")" bash "$t"
    done
fi

echo
echo "== time per step, slowest first (total $((SECONDS - started)) s)"
printf '%s\n' "${times[@]}" | sort -rn | awk '{ t = $1; $1 = ""; printf "%5d s %s\n", t, $0 }'
echo
if [ ${#failed[@]} -eq 0 ]; then
    echo "all checks passed"
else
    echo "failed: ${failed[*]}"
    exit 1
fi
