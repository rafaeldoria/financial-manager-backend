#!/bin/bash
# Startup and shutdown checks for the production image. CI does not run them: run this after changing the Dockerfile.
# Needs curl and Docker on a Linux host, because requests go straight to the container address. No database is used.
set -euo pipefail

cd "$(dirname "$0")/../.."
image=financial-manager-backend:cold-start-test
name=fm-cold-start-$$
key="base64:$(head -c 32 /dev/urandom | base64)"
stubs=$(mktemp -d)
trap 'docker rm -f "$name" >/dev/null 2>&1; rm -r "$stubs"' EXIT

# A stub named php-fpm, first in PATH, stands in for a slow, broken, or stuck PHP-FPM.
stub() {
    mkdir "$stubs/$1"
    printf '#!/bin/sh\n%s\n' "$2" > "$stubs/$1/php-fpm"
    chmod 755 "$stubs" "$stubs/$1" "$stubs/$1/php-fpm"
}
stub slow 'sleep 2; exec /usr/local/sbin/php-fpm "$@"'
stub broken 'exit 78'
stub stuck 'exec sleep 60'

fail() {
    echo "FAIL: $1" >&2
    docker logs "$name" >&2 || true
    exit 1
}

# start [stub]
start() {
    local options=()
    if [[ -n ${1:-} ]]; then
        options=(-v "$stubs/$1:/stub:ro" -e PATH=/stub:/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin)
    fi
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker run -d --name "$name" --cpus 1 -e APP_ENV=production -e APP_KEY="$key" -e SESSION_DRIVER=file \
        -e CACHE_STORE=file -e LOG_CHANNEL=stderr "${options[@]}" "$image" >/dev/null
    address=$(docker inspect -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}' "$name")
}

# Requests in a tight loop from container start. Each one is refused (curl exit code 7) or answered by Laravel.
request_until_answered() {
    local status code deadline=$((SECONDS + 30))
    while ((SECONDS < deadline)); do
        code=0
        status=$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 -H 'Accept: application/json' \
            "http://$address:8080/api/user") || code=$?
        [[ $status == 401 ]] && return
        ((code == 7)) || fail "expected a refused connection or 401, got HTTP $status (curl exit code $code)"
    done
    fail 'the application never answered'
}

# expect_clean_stop SIGNAL
expect_clean_stop() {
    local status
    docker kill -s "$1" "$name" >/dev/null
    status=$(timeout 10 docker wait "$name") || fail "still running 10 seconds after SIG$1"
    [[ $status == 0 ]] || fail "exit code $status after SIG$1"
}

docker build -q -t "$image" . >/dev/null

for run in 1 2 3 4 5; do
    start
    request_until_answered
    ! docker logs "$name" 2>&1 | grep -q 'connect() failed' || fail 'Nginx could not reach PHP-FPM'
done
echo 'ok: no 502 during 5 cold starts'

start slow
request_until_answered
echo 'ok: no 502 while PHP-FPM is slow to start'

for signal in TERM INT; do
    start
    request_until_answered
    expect_clean_stop "$signal"
    echo "ok: SIG$signal stops a running container with exit code 0"
done

start slow
sleep 1
expect_clean_stop TERM
echo 'ok: SIGTERM during startup exits with code 0'

for failure in broken stuck; do
    start "$failure"
    status=$(timeout 30 docker wait "$name") || fail "still running with a $failure PHP-FPM"
    [[ $status != 0 ]] || fail "exit code 0 with a $failure PHP-FPM"
    echo "ok: the container exits with code $status when PHP-FPM is $failure"
done
