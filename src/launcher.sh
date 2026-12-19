#!/bin/sh
# __NAME__: a Leaf app packed into one file by Eien (https://leafphp.dev/docs/eien).
# Built __BUILT__ for __TARGET__. Run it with no arguments to serve the app.
set -e

NAME='__NAME__'
ID='__ID__'
TARGET='__TARGET__'

usage() {
    self=$(basename "$0")
    echo "$NAME (build $ID, $TARGET, __BUILT__)"
    echo
    echo "Usage:"
    echo "  ./$self [--port <n>]        Serve the app (default port 8000, or \$PORT)"
    echo "  ./$self php <file> [args]   Run a PHP script inside the app, such as: php leaf db:migrate"
    echo "  ./$self unpack              Unpack without starting, and print where the app is"
    echo
    echo "Reads .env from the folder you run it in. Keeps the app's storage folder there too."
    echo "Environment: PORT, EIEN_THREADS (workers), EIEN_STORAGE (storage folder), EIEN_CACHE (unpack folder)"
}

fail() {
    echo "$NAME: $1" >&2
    exit 1
}

case "$1" in -h | --help | help) usage; exit 0 ;; esac

[ "$(uname -s)" = '__OS__' ] || fail "this file was built for $TARGET and this machine runs $(uname -s). Build again with: eien build --target <target>"

machine=$(uname -m)
supported=no
for arch in __ARCH__; do
    [ "$machine" = "$arch" ] && supported=yes
done
[ "$supported" = yes ] || fail "this file was built for $TARGET and this machine is $machine. Build again with: eien build --target <target>"

base="${EIEN_CACHE:-${XDG_CACHE_HOME:-${HOME:-/tmp}/.cache}/eien}"
dir="$base/$NAME-$ID"

if [ ! -f "$dir/.ready" ]; then
    tmp="$dir.$$"
    rm -rf "$tmp" "$dir"
    mkdir -p "$tmp" || fail "could not create $tmp. Point EIEN_CACHE at a folder this user can write to"
    tail -n +__PAYLOAD_LINE__ "$0" | tar -xzf - -C "$tmp" || fail "could not unpack into $tmp"
    chmod +x "$tmp/runtime"

    # the packed storage folder is only a starting point: the live one sits outside the unpacked copy
    [ -d "$tmp/app/storage" ] && mv "$tmp/app/storage" "$tmp/storage.packed"

    touch "$tmp/.ready"
    mv "$tmp" "$dir" 2>/dev/null || rm -rf "$tmp"
    [ -f "$dir/.ready" ] || fail "could not unpack into $dir"

    # earlier builds of this app are not needed any more
    for old in "$base/$NAME-"*; do
        [ "$old" = "$dir" ] || [ ! -d "$old" ] || rm -rf "$old"
    done
fi

if [ "$1" = unpack ]; then
    echo "$dir/app"
    exit 0
fi

if [ -d "$dir/storage.packed" ]; then
    storage="${EIEN_STORAGE:-$PWD/storage}"

    if [ ! -d "$storage" ]; then
        mkdir -p "$storage" || fail "could not create $storage. Point EIEN_STORAGE at a folder this user can write to"
        cp -R "$dir/storage.packed/." "$storage/"
    fi

    ln -sfn "$storage" "$dir/app/storage"
fi

rm -f "$dir/app/.env"

if [ -f "$PWD/.env" ]; then
    ln -s "$PWD/.env" "$dir/app/.env"
elif [ '__ENV__' = yes ]; then
    # the app loads an env file at boot: give it an empty one, so it reads the real environment
    : > "$dir/app/.env"
    echo "$NAME: no .env in $PWD, so the app only sees this shell's environment variables" >&2
fi

PORT="${PORT:-8000}"

case "$1" in
    php)
        shift
        cd "$dir/app"
        exec "$dir/runtime" php-cli "$@"
        ;;
    --port)
        [ -n "$2" ] || fail "--port needs a value"
        PORT="$2"
        ;;
    --port=*)
        PORT="${1#--port=}"
        ;;
    '') ;;
    *)
        usage >&2
        exit 1
        ;;
esac

cores=$( (nproc || sysctl -n hw.ncpu) 2>/dev/null || echo 2)

export PORT
export EIEN_APP="$dir/app"
export EIEN_THREADS="${EIEN_THREADS:-$((cores * 2))}"

echo "$NAME is on http://localhost:$PORT"

cd "$dir/app"
exec "$dir/runtime" run --config "$dir/Caddyfile" --adapter caddyfile
exit 0
