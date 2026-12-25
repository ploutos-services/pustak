#!/usr/bin/env bash
# two-machines.sh — two MODx docroots over ONE database, each with its own cache, each served by its own
# PHP server: what one does, the other serves (claude-shared design/modx-many-machines-skunkworks.md, part 3).
#
#   MODX_ROOT=<bench docroot> bash tests/two-machines.sh [--control]
#
# Needs the Protected source to be the Storage library (setup/20) and this bench's certificate to reach the
# Storage door: the upload checks put one small file in Storage and release it again.
#
# A is the bench's docroot. B is a copy of it in a scratch directory, its paths rewritten, with an empty
# cache: a second machine that shares nothing with A but the database. Each is served by `php -S` through
# tests/two-machines-router.php, which presents a request as nginx does.
#
# --control disables the cacheGeneration plugin for the run and expects the follow checks to FAIL: a
# suite that cannot go red proves nothing (P11). The plugin is enabled again on exit, whatever happens.
#
# Writes on the bench only (require_bench): one resource's content, put back on exit, and the generation.
set -uo pipefail
REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
. "$REPO/tests/lib.sh"
require_repo
require_bench
CONTROL=0; [ "${1:-}" = --control ] && CONTROL=1

A=${MODX_ROOT:?MODX_ROOT names the bench docroot, A}
[ -f "$A/index.php" ] || { echo "REFUSING TO RUN: no MODx under $A" >&2; exit 2; }
CTX=${TWO_MACHINES_CTX:-book}
ID=$(q "SELECT id FROM modx_site_content WHERE context_key='$CTX' AND published=1 AND deleted=0 AND cacheable=1
        AND class_key LIKE '%modDocument' AND uri<>'' ORDER BY id LIMIT 1;")
[ -n "$ID" ] || { echo "REFUSING TO RUN: context '$CTX' has no published, cacheable document" >&2; exit 2; }
URI=$(q "SELECT uri FROM modx_site_content WHERE id=$ID;")
PLUGIN=$(q "SELECT id FROM modx_site_plugins WHERE name='cacheGeneration';")
[ -n "$PLUGIN" ] || { echo "REFUSING TO RUN: the cacheGeneration plugin is not installed on this bench" >&2; exit 2; }
SID=$(q "SELECT value FROM modx_system_settings WHERE \`key\`='storage.protected_source';")
[ -n "$SID" ] && [ "$(q "SELECT class_key FROM modx_media_sources WHERE id=$SID;")" = 'Pustak\\Modx\\Sources\\StorageMediaSource' ] \
  || { echo "REFUSING TO RUN: the Protected source is not the Storage library on this bench (run setup/20-protected-files.py)" >&2; exit 2; }
SUFFIX=$(q "SELECT value FROM modx_context_setting WHERE context_key='$CTX' AND \`key\`='http_host';"); SUFFIX=${SUFFIX#"$CTX"}

T=$(mktemp -d); chmod 700 "$T"
B=$T/modx-b
ORIG=$T/original-content
pids=()
LINKED=''; UPNAME=''
cleanup() {
  for p in "${pids[@]}"; do stop "$p"; done
  [ -n "$LINKED" ] && local_php "$REPO/tests/two-machines-files.php" "$A" unlink "$LINKED" >/dev/null
  [ -n "$UPNAME" ] && local_php "$REPO/tests/two-machines-files.php" "$A" delete "$UPNAME" >/dev/null
  [ -s "$ORIG" ] && local_php "$REPO/tests/two-machines-save.php" "$A" "$ID" "$ORIG" >/dev/null
  q "UPDATE modx_site_plugins SET disabled=0 WHERE id=$PLUGIN;"
  q "UPDATE modx_media_sources SET class_key='Pustak\\\\Modx\\\\Sources\\\\StorageMediaSource' WHERE id=$SID;"
  local_php "$REPO/clear-cache.php" "$A" >/dev/null
  rm -rf "$T"
}
trap cleanup EXIT

# the content as it is, read through MODx so the bytes are exact
local_php -r 'define("MODX_API_MODE",true); require $argv[1]."/index.php"; $modx->initialize("mgr");
        file_put_contents($argv[3], $modx->getObject(\MODX\Revolution\modResource::class,(int)$argv[2])->get("content"));' \
    "$A" "$ID" "$ORIG"
[ -s "$ORIG" ] || { echo "REFUSING TO RUN: could not read resource $ID's content" >&2; exit 2; }

# B: A's files, not its cache, its paths pointing at itself
rsync -a --exclude=/core/cache/ "$A/" "$B/"
mkdir -p "$B/core/cache"
for f in config.core.php manager/config.core.php connectors/config.core.php core/config/config.inc.php; do
  [ -f "$B/$f" ] && sed -i "s#${A%/}/#$B/#g" "$B/$f"
done

stop() {   # stop <pid>: the background job is local_php's subshell, so its php child goes first
  pkill -P "$1" 2>/dev/null; kill "$1" 2>/dev/null
}
serve() {   # serve <docroot>: sets PORT, and adds the server to pids (no subshell, or the pid is lost)
  PORT=$((20000 + RANDOM % 20000))
  TWO_MACHINES_HOST_SUFFIX=$SUFFIX local_php -S "127.0.0.1:$PORT" -t "$1" "$REPO/tests/two-machines-router.php" \
    >>"$T/server.log" 2>&1 &
  pids+=($!)
}
serve "$A"; PA=$PORT; serve "$B"; PB=$PORT; sleep 1
get() { curl -s -m 30 -H "X-Tenant: $CTX" "http://127.0.0.1:$1/$URI"; }
gen() { q "SELECT value FROM modx_system_settings WHERE \`key\`='pustak.cache_generation';"; }
own() { cat "$1/core/cache/pustak/generation" 2>/dev/null; }
save() {   # save <docroot> <marker>
  { cat "$ORIG"; printf '\n<!-- two-machines %s -->\n' "$2"; } > "$T/content"
  local_php "$REPO/tests/two-machines-save.php" "$1" "$ID" "$T/content" >/dev/null
}

pass=0; fail=0
echo "two machines over one database: A $A, B $B; context $CTX, resource $ID (/$URI)"
if [ "$CONTROL" = 1 ]; then
  echo "CONTROL: cacheGeneration disabled and the Protected library on disk again; the follow and library checks must FAIL"
  q "UPDATE modx_site_plugins SET disabled=1 WHERE id=$PLUGIN;"
  q "UPDATE modx_media_sources SET class_key='MODX\\\\Revolution\\\\Sources\\\\modFileMediaSource' WHERE id=$SID;"
  local_php "$REPO/clear-cache.php" "$A" >/dev/null
fi

local_php "$REPO/tests/two-machines-save.php" "$A" refresh >/dev/null   # A announces once, so both start from one generation
a0=$(get "$PA"); b0=$(get "$PB")
check "$(has "$a0" '</html>')" "A serves /$URI"
check "$(has "$b0" '</html>')" "B serves /$URI, and has it in its own cache now"

m1=m1-$RANDOM
g0=$(gen); save "$A" "$m1"; g1=$(gen)
check "$([ -n "$g1" ] && [ "$g1" != "$g0" ] && echo 1 || echo 0)" "a save through A writes a new generation" "before '$g0', after '$g1'"
check "$([ "$(own "$A")" = "$g1" ] && echo 1 || echo 0)" "A records that generation as its own"
check "$(has "$(get "$PA")" "$m1")" "A serves the saved content"
b1=$(get "$PB")
check "$(has "$b1" "$m1")" "B serves the content saved through A, on its first request after the save"
check "$([ "$(own "$B")" = "$g1" ] && [ "$(gen)" = "$g1" ] && echo 1 || echo 0)" \
  "B followed A's generation, and following wrote none of its own" "database '$(gen)', B '$(own "$B")', A's '$g1'"

local_php "$REPO/tests/two-machines-save.php" "$B" refresh >/dev/null; g2=$(gen)
get "$PA" >/dev/null
check "$([ "$g2" != "$g1" ] && [ "$(own "$A")" = "$g2" ] && echo 1 || echo 0)" \
  "a refresh on B is followed by A" "database '$g2', A '$(own "$A")'"

# --- uploads: the Protected library is Storage's, so what B takes A lists, serves and links, and no disk holds it
files() { local_php "$REPO/tests/two-machines-files.php" "$@"; }
UPNAME=two-machines-$RANDOM$RANDOM.txt
printf 'two machines, one library: %s\n' "$UPNAME" > "$T/$UPNAME"
up=$(files "$B" upload "$T/$UPNAME" 2>&1)
check "$(has "$up" uploaded)" "a file uploaded through B's manager upload is taken" "$up"
check "$(has "$(files "$A" list)" "$UPNAME")" "A's file list shows the file uploaded through B"
check "$([ "$(files "$A" read "$UPNAME" | sha1sum)" = "$(sha1sum < "$T/$UPNAME")" ] && echo 1 || echo 0)" "A reads back B's upload byte for byte"
held=$(find "$A" "$B" -name "$UPNAME" 2>/dev/null)
check "$([ -z "$held" ] && echo 1 || echo 0)" "neither docroot holds the file" "$held"
read -r LINKED content < <(files "$A" link "$CTX" "$UPNAME")
check "$([ "$content" = "$(sha1sum < "$T/$UPNAME" | cut -c1-40)" ] && echo 1 || echo 0)" \
  "a Static Resource saved through A naming storage:$UPNAME holds the file's sha1" "content '$content'"
check "$(has "$(files "$B" delete "$UPNAME")" refused)" "B refuses to delete the file while a resource refers to it"
files "$A" unlink "$LINKED" >/dev/null && LINKED=''
check "$(has "$(files "$B" delete "$UPNAME")" deleted)" "B deletes it once no resource refers to it"
check "$(hasnt "$(files "$A" list)" "$UPNAME")" "A's file list no longer shows it"

stop "${pids[0]}"; sleep 0.5
check "$([ -z "$(get "$PA")" ] && echo 1 || echo 0)" "A is stopped"
m2=m2-$RANDOM; save "$B" "$m2"
check "$(has "$(get "$PB")" "$m2")" "with A stopped, B serves, and serves a save made through B"

summary
