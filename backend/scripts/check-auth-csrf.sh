#!/usr/bin/env bash
# Manual CSRF / session check for Sanctum SPA sign-in (stage 5), with curl and a cookie jar.
# Not part of CI: PHPUnit skips CSRF, so this checks the real middleware over HTTP.
#
#   cd backend && scripts/check-auth-csrf.sh [port]
#
# - starts its own PHP server with APP_ENV=testing (.env.testing → baiku_test) and stops it at the end
# - refuses to run if that environment is not the baiku_test database
# - creates one throwaway user (csrf-check-<time>@example.test) and deletes it at the end
set -uo pipefail

cd "$(dirname "$0")/.."
PORT="${1:-8766}"
BASE="http://127.0.0.1:${PORT}"
SPA="http://localhost:5173"
WORK="$(mktemp -d)"
JAR="$WORK/jar.txt"
EMAIL="csrf-check-$(date +%s)@example.test"
PASS="Check-pass-$(date +%s)"
SERVER_PID=""
FAILED=0

cleanup() {
  if [ -n "$SERVER_PID" ]; then kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; fi
  APP_ENV=testing php artisan tinker --env=testing --execute "
    if (DB::connection()->getDatabaseName() === 'baiku_test') { App\Models\User::where('email', '$EMAIL')->delete(); }
  " </dev/null >/dev/null 2>&1
  rm -rf "$WORK"
}
trap cleanup EXIT

# 1) only ever against baiku_test
DBNAME="$(php artisan tinker --env=testing --execute 'echo DB::connection()->getDatabaseName();' </dev/null 2>/dev/null | tail -1)"
if [ "$DBNAME" != "baiku_test" ]; then
  echo "Refusing to run: the testing environment uses '$DBNAME', not baiku_test." >&2
  exit 2
fi

# 2) a server for this check only; the Vite origin is stateful, as in .env.example
# (Laravel's router script expects to run from public/, like `php artisan serve` does)
(cd public && APP_ENV=testing SANCTUM_STATEFUL_DOMAINS="localhost:5173,127.0.0.1:5173" \
  exec php -S "127.0.0.1:${PORT}" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php) \
  >"$WORK/server.log" 2>&1 &
SERVER_PID=$!
for _ in $(seq 1 50); do curl -s -o /dev/null "$BASE/api/v1/health" && break; sleep 0.1; done
if ! curl -s "$BASE/api/v1/health" | grep -q '"status":"ok"'; then
  echo "The test server did not answer /api/v1/health with JSON:" >&2; tail -5 "$WORK/server.log" >&2; exit 2
fi

# request METHOD PATH [ORIGIN] [TOKEN] [JSON] → prints the status code; headers in $WORK/h, body in $WORK/b
request() {
  local method="$1" path="$2" origin="${3:-$SPA}" token="${4:-}" body="${5:-}"
  local args=(-s -o "$WORK/b" -D "$WORK/h" -w '%{http_code}' -X "$method" -b "$JAR" -c "$JAR"
              -H "Accept: application/json" -H "Origin: $origin" -H "Referer: $origin/baiku/")
  [ -n "$token" ] && args+=(-H "X-XSRF-TOKEN: $token")
  [ -n "$body" ] && args+=(-H "Content-Type: application/json" --data "$body")
  curl "${args[@]}" "$BASE$path"
}

# the XSRF-TOKEN cookie the browser would read, URL-decoded
xsrf() { awk '$6=="XSRF-TOKEN"{print $7}' "$JAR" | tail -1 | python3 -c 'import sys,urllib.parse; print(urllib.parse.unquote(sys.stdin.read().strip()))'; }

# a field of the last JSON response body, e.g. json_field errors.email.0
json_field() {
  python3 -c 'import json,sys
v=json.load(open(sys.argv[1]))
for k in sys.argv[2].split("."):
    v=v[int(k)] if isinstance(v,list) else v.get(k)
print(v)' "$WORK/b" "$1" 2>/dev/null
}

check() { # check NAME EXPECTED ACTUAL
  if [ "$2" = "$3" ]; then printf '  PASS  %-58s %s\n' "$1" "$3"; else
    printf '  FAIL  %-58s expected %s, got %s\n' "$1" "$2" "$3"; FAILED=1
    printf '        response: %s\n' "$(head -c 300 "$WORK/b" 2>/dev/null)"
  fi
}

echo "CSRF / session check against $BASE (database: $DBNAME), origin $SPA"

code=$(request GET /sanctum/csrf-cookie)
check "GET /sanctum/csrf-cookie" 204 "$code"
session_cookie=$(grep -i '^set-cookie: .*session=' "$WORK/h" | tr 'A-Z' 'a-z')
xsrf_cookie=$(grep -i '^set-cookie: xsrf-token=' "$WORK/h" | tr 'A-Z' 'a-z')
check "session cookie HttpOnly" yes "$([[ $session_cookie == *httponly* ]] && echo yes || echo no)"
check "session cookie SameSite=Lax" yes "$([[ $session_cookie == *samesite=lax* ]] && echo yes || echo no)"
check "session cookie host-only (no Domain)" yes "$([[ $session_cookie != *domain=* ]] && echo yes || echo no)"
check "XSRF-TOKEN readable by JS (no HttpOnly)" yes "$([[ $xsrf_cookie != *httponly* ]] && echo yes || echo no)"

# request bodies (built here, not inline inside $(...), where the quotes would keep their backslashes)
REGISTER="{\"name\":\"CSRF check\",\"email\":\"$EMAIL\",\"password\":\"$PASS\",\"password_confirmation\":\"$PASS\"}"
LOGIN="{\"email\":\"$EMAIL\",\"password\":\"$PASS\"}"
LOGIN_WRONG="{\"email\":\"$EMAIL\",\"password\":\"wrong-password\"}"
check "register without X-XSRF-TOKEN" 419 "$(request POST /api/v1/auth/register "$SPA" "" "$REGISTER")"
check "register with a forged X-XSRF-TOKEN" 419 "$(request POST /api/v1/auth/register "$SPA" "forged-token" "$REGISTER")"
check "register from another origin (no session at all)" 403 "$(request POST /api/v1/auth/register "https://evil.example" "$(xsrf)" "$REGISTER")"
check "register with the cookie's token" 201 "$(request POST /api/v1/auth/register "$SPA" "$(xsrf)" "$REGISTER")"
check "GET /me after register" 200 "$(request GET /api/v1/me)"
check "  /me shows the new email" "$EMAIL" "$(json_field data.email)"

check "logout without X-XSRF-TOKEN" 419 "$(request POST /api/v1/auth/logout)"
check "  still signed in after the refused logout" 200 "$(request GET /api/v1/me)"
check "logout with the token" 204 "$(request POST /api/v1/auth/logout "$SPA" "$(xsrf)")"
check "GET /me after logout" 401 "$(request GET /api/v1/me)"

check "login with a wrong password (CSRF passes, 422)" 422 "$(request POST /api/v1/auth/login "$SPA" "$(xsrf)" "$LOGIN_WRONG")"
check "  the answer is the wrong-credentials message" "ایمیل یا کلمه عبور درست نیست." "$(json_field errors.email.0)"
check "login without X-XSRF-TOKEN" 419 "$(request POST /api/v1/auth/login "$SPA" "" "$LOGIN")"
check "login with the token" 200 "$(request POST /api/v1/auth/login "$SPA" "$(xsrf)" "$LOGIN")"
check "GET /me after login" 200 "$(request GET /api/v1/me)"
check "logout" 204 "$(request POST /api/v1/auth/logout "$SPA" "$(xsrf)")"

echo
if [ "$FAILED" = 0 ]; then echo "All checks passed."; else echo "Some checks FAILED (server log: kept below)"; tail -20 "$WORK/server.log"; fi
exit "$FAILED"
