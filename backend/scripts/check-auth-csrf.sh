#!/usr/bin/env bash
# Manual CSRF / session check for Sanctum SPA sign-in (stage 5; SMS code sign-in since 9-5),
# with curl and a cookie jar.
# Not part of CI: PHPUnit skips CSRF, so this checks the real middleware over HTTP.
#
#   cd backend && scripts/check-auth-csrf.sh [port]
#
# - starts its own PHP server with APP_ENV=testing (.env.testing → baiku_test) and stops it at the end
# - refuses to run if that environment is not the baiku_test database
# - SMS codes go to a temp log file (SMS_DRIVER=log, SMS_LOG_PATH), never to storage/logs
# - creates one throwaway customer (a 0912 number from the clock) and deletes it, and its codes, at the end
set -uo pipefail

cd "$(dirname "$0")/.."
PORT="${1:-8766}"
BASE="http://127.0.0.1:${PORT}"
SPA="http://localhost:5173"
WORK="$(mktemp -d)"
JAR="$WORK/jar.txt"
PHONE="0912$(date +%s | tail -c 8)"
SMS_LOG="$WORK/sms.log"
SERVER_PID=""
FAILED=0

cleanup() {
  if [ -n "$SERVER_PID" ]; then kill "$SERVER_PID" 2>/dev/null; wait "$SERVER_PID" 2>/dev/null; fi
  APP_ENV=testing php artisan tinker --env=testing --execute "
    if (DB::connection()->getDatabaseName() === 'baiku_test') { App\Models\User::where('phone', '$PHONE')->delete(); App\Models\OtpCode::where('phone', '$PHONE')->delete(); }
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
# (codes: log driver into a temp file; one second between codes so the check does not wait a minute)
(cd public && APP_ENV=testing SANCTUM_STATEFUL_DOMAINS="localhost:5173,127.0.0.1:5173" \
  SMS_DRIVER=log SMS_LOG_PATH="$SMS_LOG" OTP_RESEND_SECONDS=1 \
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

# the code in the last SMS to the number (the log driver writes the whole message)
last_code() { grep -o "#[0-9]\{6\}" "$SMS_LOG" 2>/dev/null | tail -1 | tr -d '#'; }

# request bodies (built here, not inline inside $(...), where the quotes would keep their backslashes)
SEND="{\"phone\":\"$PHONE\"}"
verify_body() { printf '{"phone":"%s","code":"%s"%s}' "$PHONE" "$1" "${2:+,\"name\":\"$2\"}"; }

check "send a code without X-XSRF-TOKEN" 419 "$(request POST /api/v1/auth/otp/send "$SPA" "" "$SEND")"
check "send a code with a forged X-XSRF-TOKEN" 419 "$(request POST /api/v1/auth/otp/send "$SPA" "forged-token" "$SEND")"
check "send a code from another origin (no session at all)" 403 "$(request POST /api/v1/auth/otp/send "https://evil.example" "$(xsrf)" "$SEND")"
check "  no SMS was written for the refused requests" "" "$(last_code)"
check "send a code with the cookie's token" 200 "$(request POST /api/v1/auth/otp/send "$SPA" "$(xsrf)" "$SEND")"
CODE="$(last_code)"
check "  the log driver got a six-digit code" yes "$([[ $CODE =~ ^[0-9]{6}$ ]] && echo yes || echo no)"

check "verify without X-XSRF-TOKEN" 419 "$(request POST /api/v1/auth/otp/verify "$SPA" "" "$(verify_body "$CODE" "CSRF check")")"
check "verify a new number without a name (CSRF passes, 422)" 422 "$(request POST /api/v1/auth/otp/verify "$SPA" "$(xsrf)" "$(verify_body "$CODE")")"
check "  the answer asks for the name" name_required "$(json_field reason)"
check "verify with the name and the token" 201 "$(request POST /api/v1/auth/otp/verify "$SPA" "$(xsrf)" "$(verify_body "$CODE" "CSRF check")")"
remember_cookie=$(grep -i '^set-cookie: remember_web_' "$WORK/h" | tr 'A-Z' 'a-z')
check "  remember-me cookie HttpOnly" yes "$([[ $remember_cookie == *httponly* ]] && echo yes || echo no)"
check "  remember-me cookie SameSite=Lax" yes "$([[ $remember_cookie == *samesite=lax* ]] && echo yes || echo no)"
check "GET /me after sign-up" 200 "$(request GET /api/v1/me)"
check "  /me shows the number" "$PHONE" "$(json_field data.phone)"

check "logout without X-XSRF-TOKEN" 419 "$(request POST /api/v1/auth/logout)"
check "  still signed in after the refused logout" 200 "$(request GET /api/v1/me)"
check "logout with the token" 204 "$(request POST /api/v1/auth/logout "$SPA" "$(xsrf)")"
check "GET /me after logout" 401 "$(request GET /api/v1/me)"

sleep 1.2
check "send a code again (existing customer)" 200 "$(request POST /api/v1/auth/otp/send "$SPA" "$(xsrf)" "$SEND")"
CODE="$(last_code)"
WRONG="$(printf '%06d' $(( (10#$CODE + 1) % 1000000 )))"
check "verify a wrong code (CSRF passes, 422)" 422 "$(request POST /api/v1/auth/otp/verify "$SPA" "$(xsrf)" "$(verify_body "$WRONG")")"
check "  the answer is wrong_code" wrong_code "$(json_field reason)"
check "verify the right code" 200 "$(request POST /api/v1/auth/otp/verify "$SPA" "$(xsrf)" "$(verify_body "$CODE")")"
check "GET /me after sign-in" 200 "$(request GET /api/v1/me)"
check "the old email login route is gone" 404 "$(request POST /api/v1/auth/login "$SPA" "$(xsrf)" '{"email":"a@b.c","password":"x"}')"
check "logout" 204 "$(request POST /api/v1/auth/logout "$SPA" "$(xsrf)")"

echo
if [ "$FAILED" = 0 ]; then echo "All checks passed."; else echo "Some checks FAILED (server log: kept below)"; tail -20 "$WORK/server.log"; fi
exit "$FAILED"
