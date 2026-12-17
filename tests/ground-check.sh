#!/usr/bin/env bash
# ground-check.sh — does this ground WORK for a reader: sign in, read a page, write one and read it back.
#
#     bash tests/ground-check.sh
#
# The manifest's `check` entrypoint (service.json identity.entrypoints): the one command a move, a
# rebuild or an upgrade runs before and after, on any ground, with that ground's own test identity.
# A health answer (/.well-known/estate-brand.json) says the site answers; this says a reader can work.
#
#   1. WRITE through MODX's own processor (resource/create, as the manager does), in the context the
#      ground serves first: a page whose body is a value made for this run. Read back from the
#      database. The protection plugin puts it in the context's page group on save.
#   2. ANONYMOUS, the page is not served — so the read in 4 needed the sign-in.
#   3. SIGN IN at the ground's door as the suites' machine identity (drill_reader, lib.sh): the
#      door's form by that identity's password, from the vault on a dev box and from the rendered
#      MODX_DOOR_* pair on a ground with none.
#   4. READ, signed in: the context's own home page is served, and the page written in 1 is served
#      with this run's value in it.
# The page and the session are removed on exit, whatever happened.
#
# GROUND-NEUTRAL: every name, scheme and port is read from the ground's own database (lib.sh), the
# PHP is the ground's (MODX_PHP_RUN), and a ground with no test identity at a non-production door
# REFUSES (exit 2): "could not check" is never a pass. Production holds no test identity, so this
# refuses there until one is placed.
#
# SEEN RED (P11): with the bench's config.context.php moved aside every request is the estate's 404,
# and steps 2 and 4 fail.
set -uo pipefail

IP=${MODX_TEST_IP:-127.0.0.1}
REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
TAG=ground-check-
NONCE="$TAG$(date +%s)-$$-$RANDOM"

. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
# The context is the GROUND's: the first that signs readers in at a door, read from its database, so the
# check needs no copy of the estate beside it. MODX_TEST_CTX names another.
CTX=${MODX_TEST_CTX:-$(q "SELECT context_key FROM modx_context_setting WHERE \`key\`='sso.oidc_client_id' AND value<>'' ORDER BY context_key LIMIT 1;")}
[ -n "$CTX" ] || { echo "REFUSING TO RUN: no MODX_TEST_CTX, and no context on this ground signs anybody in at a door" >&2; exit 2; }
HOST=${MODX_TEST_HOST:-$(ctx_host "$CTX")} || exit 2
read -r SCHEME PORT < <(host_origin "$HOST")
DOOR=$(host_door "$HOST") || exit 2

require_repo
require_bench
require_nonprod_door

echo "ground check: $CTX at $SCHEME://$DOOR — sign in, read, write and read back"

reader=$(drill_reader)   # a machine identity, never a person
[ -n "$reader" ] || { echo "REFUSING TO RUN: drill_reader could not seat the suites' machine identity on this ground." >&2; exit 2; }
door_can_sign_in "$reader" || { echo "REFUSING TO RUN: this ground holds no password for $reader at its door (no vault, no MODX_DOOR_USER pair)." >&2; exit 2; }

home=$(q "SELECT value FROM modx_context_setting WHERE context_key='$CTX' AND \`key\`='site_start';")
tpl=$(q "SELECT template FROM modx_site_content WHERE id='${home:-0}';")
[ -n "$home" ] && [ -n "$tpl" ] || { echo "REFUSING TO RUN: context '$CTX' has no site_start page to read." >&2; exit 2; }

tmp=$(mktemp -d); chmod 700 "$tmp"
jar="$tmp/cookies"
cleanup() {
  local ids sid
  ids=$(q "SELECT id FROM modx_site_content WHERE alias LIKE '$TAG%';" | tr '\n' ',' | sed 's/,$//')
  if [ -n "$ids" ]; then
    q "DELETE FROM modx_document_groups WHERE document IN ($ids);" >/dev/null 2>&1
    q "DELETE FROM modx_site_content WHERE id IN ($ids);" >/dev/null 2>&1
  fi
  sid=$(awk '/PHPSESSID/ {print $7}' "$jar" 2>/dev/null | tail -1)
  [ -n "$sid" ] && q "DELETE FROM modx_session WHERE id='$sid';" >/dev/null 2>&1
  modx_php -- "$MODX_ROOT" < "$REPO/clear-cache.php" >/dev/null 2>&1 || true
  rm -rf "$tmp"
}
trap cleanup EXIT

# --- 1. write, through MODX's own processor ---------------------------------------------------------
id=$(modx_php -d error_reporting=E_ALL -- "$MODX_ROOT" "$CTX" "$NONCE" "$tpl" <<'PHP' 2>"$tmp/create.err"
<?php
define('MODX_API_MODE', true);
$root = $argv[1] ?? '';
if (!$root || !is_file($root . '/index.php')) { fwrite(STDERR, "no index.php under '$root'\n"); exit(2); }
require_once $root . '/index.php';
$modx->initialize('mgr');
[, , $ctx, $alias, $tpl] = $argv + [null, null, null, null, 0];
$modx->user = $modx->getObject(MODX\Revolution\modUser::class, ['sudo' => 1]);   // the install's administrator
$r = $modx->runProcessor('resource/create', [
    'context_key' => $ctx, 'pagetitle' => $alias, 'alias' => $alias, 'parent' => 0,
    'template' => (int) $tpl, 'published' => 1, 'hidemenu' => 1, 'searchable' => 0, 'cacheable' => 0,
    'content' => '<p>' . $alias . '</p>', 'class_key' => 'MODX\\Revolution\\modDocument',
]);
$o = $r ? $r->getObject() : null;
echo (is_array($o) && !empty($o['id'])) ? (int) $o['id'] : '';
PHP
)
check "$([ -n "$id" ] && echo 1 || echo 0)" "wrote a page through MODX's resource/create" "$(head -c 300 "$tmp/create.err")"
[ -n "$id" ] || { summary; exit 1; }
back=$(q "SELECT content FROM modx_site_content WHERE id=$id;")
check "$(has "$back" "$NONCE")" "...and the database reads its value back" "content: '${back:0:120}'"
grouped=$(q "SELECT COUNT(*) FROM modx_document_groups WHERE document=$id;")
check "$([ "${grouped:-0}" -ge 1 ] && echo 1 || echo 0)" "...and it is protected on save (in a page group)"
uri=$(q "SELECT uri FROM modx_site_content WHERE id=$id;")
clear_cache

# Where the ground's name is dialled: its own address (MODX_TEST_IP, default this box's loopback), or with
# MODX_TEST_CONNECT=<ip>:<port> another listener answering for the same names — a bench that is not the one
# this box's web server serves (the build-from-nothing drill serves its scratch bench so).
if [ -n "${MODX_TEST_CONNECT:-}" ]; then
  R=(--connect-to "${DOOR%%:*}:$PORT:$MODX_TEST_CONNECT")
else
  R=(--resolve "${DOOR%%:*}:$PORT:$IP")
fi
C=(curl -sS "${R[@]}" -b "$jar" -c "$jar" -m 20)
PAGE="$SCHEME://$DOOR/$uri"

# --- 2. anonymous: not served -------------------------------------------------------------------------
anon_code=$(curl -sS "${R[@]}" -m 20 -o "$tmp/anon" -w '%{http_code}' "$PAGE")
check "$([ "$anon_code" != 200 ] && [ "$(has "$(cat "$tmp/anon")" "$NONCE")" = 0 ] && echo 1 || echo 0)" \
      "anonymous, the page is not served ($anon_code)" "a reader who never signed in got the page"
check "$([ "$anon_code" != 000 ] && [ "$anon_code" != 404 ] && echo 1 || echo 0)" \
      "...and the ground answered (not 000, not 404)" "got $anon_code"

# --- 3. sign in at the door ---------------------------------------------------------------------------
loc=$("${C[@]}" -o /dev/null -w '%{redirect_url}' "$SCHEME://$DOOR/sso-login?sso=go")
cb=$([ -n "$loc" ] && idp_sign_in "$loc" "$reader")
check "$([ -n "$cb" ] && echo 1 || echo 0)" "the door signs $reader in" "sso-login sent us to '${loc:0:120}'"
[ -n "$cb" ] && "${C[@]}" -o /dev/null "$cb"
sid=$(awk '/PHPSESSID/ {print $7}' "$jar" 2>/dev/null | tail -1)
signed=$([ -n "$sid" ] && q "SELECT data FROM modx_session WHERE id='$sid';" | grep -c 'user.token')
check "$([ "${signed:-0}" -ge 1 ] && echo 1 || echo 0)" "...and MODX holds a signed-in session for it" "session '${sid:-none}'"

# --- 4. read, signed in -------------------------------------------------------------------------------
home_code=$("${C[@]}" -o "$tmp/home" -w '%{http_code}' "$SCHEME://$DOOR/")
check "$([ "$home_code" = 200 ] && echo 1 || echo 0)" "signed in, the context's home page is served" "got $home_code"
page_code=$("${C[@]}" -o "$tmp/page" -w '%{http_code}' "$PAGE")
check "$([ "$page_code" = 200 ] && [ "$(has "$(cat "$tmp/page")" "$NONCE")" = 1 ] && echo 1 || echo 0)" \
      "signed in, the page written in step 1 is served with this run's value" "got $page_code: $(sed 's/<[^>]*>/ /g' "$tmp/page" | tr -s ' \n' ' ' | head -c 200)"

summary
