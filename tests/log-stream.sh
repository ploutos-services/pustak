#!/usr/bin/env bash
# log-stream.sh — MODX's log is a stream: a line MODX logs reaches PHP's error_log(), not a file in
# the docroot (twelve-factor's eleventh factor: logs are a stream).
#
# Plugin errorLogStream (OnContextInit) hands MODX common/lib/ErrorLogRegister when the system setting
# estate_log_target is error_log; setup/02-system-settings.py writes that row on every ground. Two arms,
# each a MODX started on the ground's own PHP the way setup/ scripts start it, logging one unique line
# at ERROR, with PHP's error_log pointed at the process's standard error and the two output streams
# kept apart. Standard error, not a temporary file: on staging modx_php runs PHP INSIDE the container,
# which cannot see a host path, so PHP fell back to standard error and the probe read the line as
# printed output (modx_staging_tests, 2026-12-12). Standard error is also where a container's log
# stream is read, which is the factor this suite proves.
#   1. as deployed: the line is in PHP's error log and NOT in MODX's file (error_log_filepath).
#   2. SEEN RED (P11): the plugin disabled for the arm — the line is in MODX's file and NOT in PHP's
#      error log. Arm 1 passing while arm 2 also "passes" would mean the probe cannot tell; it can.
# The plugin is re-enabled on exit whatever happens. BENCH ONLY: arm 2 writes the plugin row.
#
#   bash tests/log-stream.sh
set -uo pipefail

REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
require_repo
require_bench

pid=$(q "SELECT p.id FROM modx_site_plugins p JOIN modx_site_plugin_events e ON e.pluginid=p.id
         WHERE p.name='errorLogStream' AND p.disabled=0 AND e.event='OnContextInit' LIMIT 1;")
[ -n "$pid" ] || { echo "REFUSING TO RUN: errorLogStream is not installed, enabled and bound to OnContextInit — run setup/deploy-local.sh first." >&2; exit 2; }
want=$(q "SELECT value FROM modx_system_settings WHERE \`key\`='estate_log_target';")
[ "$want" = error_log ] || { echo "REFUSING TO RUN: estate_log_target is '${want:-absent}', not error_log — run setup/02-system-settings.py first." >&2; exit 2; }
dir=$(q "SELECT value FROM modx_system_settings WHERE \`key\`='error_log_filepath';")
name=$(q "SELECT value FROM modx_system_settings WHERE \`key\`='error_log_filename';")
modx_file="${dir%/}/${name:-error.log}"
[ -n "$dir" ] || { echo "REFUSING TO RUN: error_log_filepath is not set, so there is no MODX file to tell the stream from." >&2; exit 2; }

tmp=$(mktemp -d); chmod 700 "$tmp"
disabled=0
cleanup() {
  [ "$disabled" = 1 ] && { q "UPDATE modx_site_plugins SET disabled=0 WHERE id=$pid;"; clear_cache >/dev/null 2>&1; }
  rm -rf "$tmp"
}
trap cleanup EXIT

# log_once <marker> <php error log>: start MODX as a setup script does and log the marker at ERROR.
# PHP's error log is the process's standard error, captured into <php error log>; standard output
# goes to $tmp/out on its own.
log_once() {
  modx_php -d log_errors=1 -d error_log=/dev/stderr -r '
    require $argv[1] . "/config.core.php";
    require MODX_CORE_PATH . "vendor/autoload.php";
    $modx = new \MODX\Revolution\modX();
    $modx->initialize("mgr");
    $modx->log(\MODX\Revolution\modX::LOG_LEVEL_ERROR, $argv[2]);
  ' -- "$MODX_ROOT" "$1" >"$tmp/out" 2>"$2"
}
in_file() { [ -f "$2" ] && grep -qF "$1" "$2" && echo 1 || echo 0; }

echo "MODX's log is a stream (plugin errorLogStream, estate_log_target=error_log)"

m1="log-stream-probe-$$-$RANDOM-deployed"
log_once "$m1" "$tmp/php1.log"
check "$(in_file "$m1" "$tmp/php1.log")" "a line MODX logs reaches PHP's error_log" "php log: $(head -c 300 "$tmp/php1.log" 2>/dev/null); out: $(head -c 300 "$tmp/out")"
check "$([ "$(in_file "$m1" "$modx_file")" = 0 ] && echo 1 || echo 0)" "...and is not written to MODX's file $modx_file"
check "$(hasre "$(cat "$tmp/php1.log" 2>/dev/null)" "MODX \\[ERROR\\].* $m1")" "...as one line naming MODX and its level"
check "$([ ! -s "$tmp/out" ] && echo 1 || echo 0)" "...and nothing is printed to the output (the page body, on the web)" "out: $(head -c 300 "$tmp/out")"

q "UPDATE modx_site_plugins SET disabled=1 WHERE id=$pid;"; disabled=1; clear_cache >/dev/null 2>&1
m2="log-stream-probe-$$-$RANDOM-disabled"
log_once "$m2" "$tmp/php2.log"
check "$(in_file "$m2" "$modx_file")" "seen red: with the plugin disabled the line falls back to MODX's file"
check "$([ "$(in_file "$m2" "$tmp/php2.log")" = 0 ] && echo 1 || echo 0)" "...and PHP's error_log does not have it, so arm 1 measured the plugin"
check "$([ ! -s "$tmp/out" ] && echo 1 || echo 0)" "...and still nothing is printed to the output" "out: $(head -c 300 "$tmp/out")"

summary
