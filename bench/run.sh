#!/usr/bin/env bash
# Layer 0 benchmark: the same app served several ways.
#
#   bench/run.sh <app-dir> <route> [route...]
#
# Servers compared:
#   php-s          PHP's built-in server (what most dev commands start)
#   frankenphp     stock FrankenPHP, zero config
#   eien           eien serve (dev settings)
#   eien-classic   eien serve --prod --no-worker
#   eien-prod      eien serve --prod (worker mode for Leaf apps)
#
# Servers are run interleaved for $ROUNDS rounds and the median run is reported, because
# run order alone moved results by 20-30% on a laptop.
#
# Load: bench/load.rs (eien-load), $CONNECTIONS keep-alive connections, 2s warm-up, then $SECONDS_PER_RUN.
# Extra flags for both eien variants: EIEN_FLAGS="--threads 15"

set -u

APP="$(cd "$1" && pwd)"; shift
ROUTES=("$@")

HERE="$(cd "$(dirname "$0")" && pwd)"
EIEN="$HERE/../bin/eien"
FRANKEN="${EIEN_RUNTIME:-$HOME/.eien/bin/frankenphp}"
LOAD="$HERE/target/release/eien-load"
SECONDS_PER_RUN="${SECONDS_PER_RUN:-6}"
CONNECTIONS="${CONNECTIONS:-32}"
ROUNDS="${ROUNDS:-3}"
SERVERS="${SERVERS:-php-s frankenphp eien-classic eien-prod}"
EIEN_FLAGS="${EIEN_FLAGS:-}"
PORT=8391
TMP="$(mktemp -d)"

docroot="$APP"
[ -f "$APP/public/index.php" ] && docroot="$APP/public"

wait_up() {
    for _ in $(seq 1 50); do
        curl -s -o /dev/null --max-time 1 "http://127.0.0.1:$PORT/" && return 0
        perl -e 'select(undef, undef, undef, 0.2)'
    done
    return 1
}

measure() {
    local url="http://127.0.0.1:$PORT$1"

    local status
    status="$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$url")"
    if [ "$status" != "200" ]; then
        echo "0 req/s  HTTP $status"
        return
    fi

    "$LOAD" "$url" --connections "$CONNECTIONS" --seconds "$SECONDS_PER_RUN" --warmup 2
}

run_server() {
    local name="$1"; shift

    ( cd "$APP" && exec "$@" ) > "$TMP/server.log" 2>&1 &
    local pid=$!

    if wait_up; then
        for route in "${ROUTES[@]}"; do
            measure "$route" >> "$TMP/$name$(echo "$route" | tr '/' '_')"
        done
    else
        echo "$name did not start: $(tail -1 "$TMP/server.log" | cut -c1-120)" >&2
    fi

    kill "$pid" 2> /dev/null
    wait "$pid" 2> /dev/null
    perl -e 'select(undef, undef, undef, 0.5)'
}

start() {
    case "$1" in
        php-s)       run_server "$1" php -S "127.0.0.1:$PORT" -t "$docroot" "$docroot/index.php" ;;
        frankenphp)  run_server "$1" "$FRANKEN" php-server --listen "127.0.0.1:$PORT" --root "$docroot" ;;
        eien)      run_server "$1" php "$EIEN" serve "$APP" --port "$PORT" $EIEN_FLAGS ;;
        eien-classic) run_server "$1" php "$EIEN" serve "$APP" --port "$PORT" --prod --no-worker $EIEN_FLAGS ;;
        eien-prod) run_server "$1" php "$EIEN" serve "$APP" --port "$PORT" --prod $EIEN_FLAGS ;;
    esac
}

echo "app: $APP"
echo "median of $ROUNDS rounds, $CONNECTIONS connections, ${SECONDS_PER_RUN}s each${EIEN_FLAGS:+, eien flags: $EIEN_FLAGS}"
echo

# Rotate the order every round so no server always runs after the same neighbour.
order=($SERVERS)

for _ in $(seq 1 "$ROUNDS"); do
    for server in "${order[@]}"; do
        start "$server"
    done

    order=("${order[@]:1}" "${order[0]}")
done

for server in $SERVERS; do
    for route in "${ROUTES[@]}"; do
        file="$TMP/$server$(echo "$route" | tr '/' '_')"
        [ -f "$file" ] || continue

        median="$(sort -n "$file" | sed -n "$(( (ROUNDS + 1) / 2 ))p")"
        spread="$(sort -n "$file" | awk 'NR == 1 { low = $1 } { high = $1 } END { printf "%d-%d", low, high }')"

        printf '%-13s %-7s %s  (range %s)\n' "$server" "$route" "$median" "$spread"
    done
done

rm -rf "$TMP"
