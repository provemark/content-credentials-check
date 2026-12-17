#!/usr/bin/env bash
# SPEC-001 amendment 2, AC12 (revised) against the development ResourceSpace
# in docker/: the plugin directory lies under the web root, so every PHP file
# in it, vendor/ included, is requested over HTTP without logging in. Each
# must answer in one of three ways:
#   - HTTP 200 with an empty body;
#   - only the plugin's pages (pages/setup.php, pages/report.php,
#     pages/review.php, pages/review_many.php, pages/values.php,
#     pages/officer.php and pages/trust.php; SPEC-001 amendment 3): a redirect to the login page;
#   - only a file under vendor/provemark/c2pa-verifier/src/: HTTP 500 with an
#     empty body and exactly one error-log entry, a "Class/Interface ... not
#     found" for a name in Provemark\C2paVerifier\, at that file's own class
#     declaration (no autoloader when requested on its own; no code runs).
# The error log must gain no other entry.
#
# Usage: tests/integration/plugin-http.sh
# Leaves behind: nothing. The plugin ends deactivated.

set -uo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
# shellcheck source-path=SCRIPTDIR source=../lib/resourcespace.sh
. "$root/tests/lib/resourcespace.sh"
rs_load_credentials

plugin=c2pa_check
dir="$root/plugin/$plugin"
tmp="$(mktemp -d)"
admin_jar="$tmp/admin.txt"
fails=0
pass() { echo "ok   - $1"; }
fail() { echo "FAIL - $1"; fails=$((fails + 1)); }
check() { local name="$1"; shift; if "$@"; then pass "$name"; else fail "$name"; fi; }
eq() { [ "$1" = "$2" ]; }

cleanup() {
    rs_set_plugin "$admin_jar" deactivate "$plugin"
    rm -rf "$tmp"
}
trap cleanup EXIT

log_lines() { docker exec "$rs_app" sh -c 'wc -l < /var/log/apache2/error.log'; }
new_log_lines() { docker exec "$rs_app" sh -c "tail -n +$(( $1 + 1 )) /var/log/apache2/error.log"; }

rs_login "$admin_jar" "$username" "$password"
rs_set_plugin "$admin_jar" activate "$plugin"
check "plugin is active" eq "$(rs_sql "SELECT inst_version FROM plugins WHERE name = '$plugin'")" "$(rs_plugin_version)"
check "vendor/ is installed" test -d "$dir/vendor/provemark/c2pa-verifier/src"
log_start="$(log_lines)"

src_prefix="vendor/provemark/c2pa-verifier/src/"
count=0
failing_src=()
while IFS= read -r file; do
    count=$((count + 1))
    url="$rs_url/plugins/$plugin/$file"
    answer="$(curl -s -o "$tmp/body" -w '%{http_code} %{redirect_url}' "$url")"
    size="$(wc -c < "$tmp/body" | tr -d ' ')"
    if [[ "$file" =~ ^pages/(setup|report|review|review_many|values|officer|trust)\.php$ ]]; then
        check "$file redirects to the login page" eq "${answer%%\?*}" "302 $rs_url/login.php"
    elif [ "$answer $size" = "500  0" ] && [ "${file#"$src_prefix"}" != "$file" ]; then
        failing_src+=("$file") # judged against the error log below
    else
        check "$file answers 200, empty" eq "$answer $size" "200  0"
    fi
done < <(cd "$dir" && find . -name '*.php' -type f | sed 's|^\./||' | sort)

check "at least the plugin's own PHP files were requested" test "$count" -ge 11

# Every new log line must be the one allowed error of one of those src/ files,
# and each of those files must have exactly one such line.
new_log="$(new_log_lines "$log_start")"
printf '%s\n' "$new_log" > "$tmp/log"
printf '%s\n' "${failing_src[@]+"${failing_src[@]}"}" > "$tmp/failing"
verdict="$(python3 -I - "$tmp/log" "$tmp/failing" "$dir" "/var/www/html/plugins/$plugin/" <<'PYCHECK'
import re, sys
log_file, failing_file, host_dir, served = sys.argv[1:5]
lines = [l for l in open(log_file).read().splitlines() if l.strip()]
failing = [f for f in open(failing_file).read().splitlines() if f]
allowed = re.compile(
    r'PHP Fatal error:  Uncaught Error: (?:Class|Interface) '
    r'"Provemark(?:\\\\|\\)C2paVerifier(?:\\\\|\\)[A-Za-z0-9_\\]+" not found in '
    + re.escape(served) + r'(\S+):(\d+)')
declaration = re.compile(r'^\s*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|enum|trait)\s')
seen = {}
problems = []
for line in lines:
    m = allowed.search(line)
    if not m:
        problems.append('other log entry: ' + line[:200])
        continue
    file, number = m.group(1), int(m.group(2))
    seen[file] = seen.get(file, 0) + 1
    source = open(host_dir + '/' + file).read().splitlines()
    if number < 1 or number > len(source) or not declaration.search(source[number - 1]):
        problems.append(f'{file}:{number} is not its class declaration')
for file in failing:
    if seen.get(file, 0) != 1:
        problems.append(f'{file}: {seen.get(file, 0)} matching log entries, expected 1')
for file in seen:
    if file not in failing:
        problems.append(f'{file}: log entry without an HTTP 500 for it')
print('\n'.join(problems) if problems else 'ok')
PYCHECK
)"
check "every HTTP 500 is a class or interface not found at its own declaration in src/, and the log has nothing else" \
    eq "$verdict" "ok"
[ "$verdict" != "ok" ] && echo "$verdict"
echo "     ${#failing_src[@]} files under $src_prefix stop at their declaration when requested on their own"

echo
if [ "$fails" -eq 0 ]; then echo "all passed ($count files)"; else echo "$fails failed ($count files)"; fi
[ "$fails" -eq 0 ]
