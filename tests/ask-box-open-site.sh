#!/usr/bin/env bash
# ask-box-open-site.sh — a site open to everyone shows no "Ask" box.
#
#     bash tests/ask-box-open-site.sh
#
# folderSearch asks the estate search AS THE READER, with the token their sign-in gave. On an open site
# nobody signs in, so the box could only answer "Sign in to ask about these pages." The snippet draws
# no box where the context names no protected_page.
#
# Asserted over HTTP on each open context's home, signed out, with ?ask=<words>: the folder page is
# served (the control: its table is in the body), and the body holds neither the box nor the refusal.
# The open contexts are read from the database, never listed here. A ground with none has nothing to
# check and says so. Every request is pinned to this box with --resolve, as tests/head-favicon.sh does.
#
# READ-ONLY. Creates nothing, changes nothing.
set -uo pipefail

IP=${MODX_TEST_IP:-127.0.0.1}
REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)

. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
require_repo
require_bench

echo "the Ask box — absent on a site open to everyone"

contexts=$(q "SELECT s.context_key FROM modx_context_setting s
              WHERE s.\`key\`='http_host'
                AND s.context_key NOT IN (SELECT context_key FROM modx_context_setting WHERE \`key\`='protected_page')
              ORDER BY s.context_key;") || {
  # A query that failed is not a ground with no open site: read as one, this suite passed on a wrong
  # password (run-all.sh --requirements on staging).
  echo "REFUSING: the database did not answer the open-context query (MODX_DB_HOST, MODX_DB_USER, MODX_DB_PASS)" >&2
  exit 2
}
if [ -z "$contexts" ]; then
  check 1 "this ground has no open site: nothing to check" ""
  summary; exit $?
fi

for ctx in $contexts; do
  host=$(ctx_host "$ctx") || exit 2
  read -r scheme port < <(host_origin "$host")
  door=$(host_door "$host") || exit 2
  body=$(curl -sS --resolve "${door%%:*}:$port:$IP" -m 20 "$scheme://$door/?ask=zzask" 2>&1)
  check "$(has "$body" 'estate-table')" "$ctx: the home is served as a folder page, signed out" "$(printf '%s' "$body" | head -c 200)"
  check "$([ "$(has "$body" 'name="ask"')" = 0 ] && echo 1 || echo 0)" "$ctx: no Ask box" "the body holds name=\"ask\""
  check "$([ "$(has "$body" 'Sign in to ask')" = 0 ] && echo 1 || echo 0)" "$ctx: no 'Sign in to ask' line" "the body holds the refusal"
done

summary
