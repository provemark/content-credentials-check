#!/usr/bin/env bash
# Shared helpers for scripts that talk to the development ResourceSpace in
# docker/. Source this file; it defines functions only.
#
# Requires: root (repository root). Reads docker/admin.local and
# docker/db.env (untracked). Container names from docker/docker-compose.yaml.
# shellcheck disable=SC2154 # root comes from the caller; username and password from admin.local

rs_url="${RS_URL:-http://localhost:8080}"
rs_app=c2pa-rs-app
rs_db=c2pa-rs-db

rs_load_credentials() {
    set -a
    # shellcheck source=/dev/null # untracked; defines username and password
    . "$root/docker/admin.local"
    # shellcheck source-path=SCRIPTDIR source=../../docker/db.env.example
    . "$root/docker/db.env"
    set +a
    : "${username:?admin.local has no username}" "${password:?admin.local has no password}"
    local scramble
    # shellcheck disable=SC2016 # PHP code
    scramble="$(docker exec "$rs_app" php -r 'include "/var/www/html/include/config.php"; echo $api_scramble_key;')"
    rs_apikey="$(printf '%s' "$username$scramble" | shasum -a 256 | cut -d' ' -f1)"
}

# rs_api <query without user=...> [extra curl args]: signed API call as the administrator
rs_api() {
    local q="user=$username&$1"; shift
    local sign; sign="$(printf '%s' "$rs_apikey$q" | shasum -a 256 | cut -d' ' -f1)"
    curl -s -X POST "$rs_url/api/" --form-string "user=$username" \
        --form-string "query=$q" --form-string "sign=$sign" "$@"
}

# rs_sql <statement>: run SQL in the test database, tab-separated output
rs_sql() {
    docker exec "$rs_db" mariadb -u"$MYSQL_USER" -p"$MYSQL_PASSWORD" "$MYSQL_DATABASE" -B -N -e "$1"
}

# rs_plugin_version: the version in the plugin's YAML, as ResourceSpace stores it
rs_plugin_version() { sed -n 's/^version: *//p' "$root/plugin/c2pa_check/c2pa_check.yaml"; }

# rs_login <cookie-jar> <username> <password>: start a web session
rs_login() {
    curl -s -c "$1" -b "$1" -o /dev/null "$rs_url/login.php"
    curl -s -c "$1" -b "$1" -o /dev/null "$rs_url/login.php" \
        --data-urlencode "username=$2" --data-urlencode "password=$3" \
        --data-urlencode "Submit=Log in"
}

# rs_csrf <cookie-jar> <page>: the CSRF token ResourceSpace put on a page
rs_csrf() {
    curl -s -b "$1" "$rs_url/$2" \
        | grep -oE '"CSRFToken":"[^"]+"' | head -1 | sed -E 's/.*:"([^"]+)"/\1/'
}

# rs_set_plugin <cookie-jar> <activate|deactivate> <plugin>: through the Plugins page
rs_set_plugin() {
    local token
    token="$(rs_csrf "$1" pages/team/team_plugins.php)"
    curl -s -b "$1" -o /dev/null "$rs_url/pages/team/team_plugins.php" \
        --data-urlencode "$2=$3" --data-urlencode "CSRFToken=$token"
}

# rs_test_user_login <cookie-jar>: create or update "c2pa_test_user" (General
# Users, no permission "a") with a fresh random password, and log it in
rs_test_user_login() {
    local user=c2pa_test_user ref json pw
    pw="Tu-$(openssl rand -hex 10)-Aa9!"
    ref="$(rs_sql "SELECT ref FROM user WHERE username='$user'")"
    if [ -z "$ref" ]; then
        ref="$(rs_api "function=new_user&param1=$user&param2=2" \
            | python3 -I -c 'import sys, json; print(json.load(sys.stdin)["data"]["ref"])')"
    fi
    json="$(printf '{"password":"%s","fullname":"Test User (fictitious)","email":"user@example.test","usergroup":2,"approved":1}' "$pw")"
    rs_api "function=save_user&param1=$ref&param2=$(python3 -I -c 'import sys, urllib.parse; print(urllib.parse.quote(sys.argv[1]))' "$json")" >/dev/null
    rs_login "$1" "$user" "$pw"
}

# The verifier version pinned in plugin/c2pa_check/composer.lock, without the
# leading "v" (SPEC-001 amendment 4): tests compare the installed version
# with this, so that an update changes AC8 and its test only.
rs_locked_verifier_version() {
    # shellcheck disable=SC2016 # PHP code
    php -r '
        $lock = json_decode(file_get_contents($argv[1]), true);
        foreach ($lock["packages"] as $p) {
            if ($p["name"] === "provemark/c2pa-verifier") { echo ltrim($p["version"], "v"); }
        }' "$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)/plugin/c2pa_check/composer.lock"
}
