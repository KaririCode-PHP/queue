#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/../.."
command -v php >/dev/null
command -v redis-server >/dev/null
command -v redis-cli >/dev/null
test -f vendor/autoload.php || { echo 'Run composer install --no-dev --no-plugins --no-scripts first.' >&2; exit 1; }
export QUEUE_BENCH_PORT="${QUEUE_BENCH_PORT:-16379}"
[[ "$QUEUE_BENCH_PORT" =~ ^[0-9]{4,5}$ ]] || exit 1
tmp=$(mktemp -d)
out=$(mktemp -d ./queue-results-XXXXXXXX)
echo "Output: $out"
server=''
cleanup() {
    if [[ -n "$server" ]]; then
        kill "$server" 2>/dev/null || true
        wait "$server" || true
    fi
    rm -f "$tmp/redis.log" "$tmp/redis.pid"
    rmdir "$tmp" || true
}
trap cleanup EXIT
unset REDISCLI_AUTH
redis-server --bind 127.0.0.1 --port "$QUEUE_BENCH_PORT" --dir "$tmp" --daemonize no \
    --pidfile "$tmp/redis.pid" --save '' --appendonly no --logfile "$tmp/redis.log" &
server=$!
ready=0
for ((i=0; i<100; i++)); do
    if ! kill -0 "$server" 2>/dev/null; then break; fi
    if redis-cli -h 127.0.0.1 -p "$QUEUE_BENCH_PORT" INFO server 2>/dev/null | tr -d '\r' | grep -Fx "process_id:$server" >/dev/null; then
        ready=1
        break
    fi
    sleep .05
done
if [[ "$ready" != 1 ]]; then
    cat "$tmp/redis.log" >&2
    echo 'Could not verify the private Redis process. Choose another QUEUE_BENCH_PORT.' >&2
    exit 1
fi
phpcmd=(php -d memory_limit=64M -d opcache.enable_cli=0 -d zend.assertions=1)
"${phpcmd[@]}" -v
"${phpcmd[@]}" -m
"${phpcmd[@]}" -i | grep -E '^(memory_limit|opcache.enable_cli|zend.assertions|Redis Version) '
redis-server --version
redis-cli -p "$QUEUE_BENCH_PORT" ping
"${phpcmd[@]}" tools/quality/bench-queue-run.php "$@" | tee "$out/trials.jsonl"
if [[ $# -eq 0 ]]; then
    "${phpcmd[@]}" tools/quality/bench-queue-probes.php | tee "$out/probes.jsonl"
    "${phpcmd[@]}" tools/quality/bench-queue-verify.php "$out/trials.jsonl" > "$out/summary.csv"
    cat "$out/summary.csv"
fi
test "$(redis-cli -p "$QUEUE_BENCH_PORT" dbsize)" = 0
echo "Output: $out"
