#!/usr/bin/env bash
# remove-context.sh — a context the estate no longer declares is removed, with its documents.
#
#     bash tests/remove-context.sh
#
# Drills setup/23-remove-context.php against claude-shared design/ideas-context-removal-and-dev-address-skunkworks.md
# section 4, on the bench, with a throwaway context of its own (zzgone: a parent page, a child, a setting, an
# access row), so no real context is touched:
#
#   declared in the estate file: refused, nothing written
#   a page of another context whose parent is inside it: refused, the page named, nothing written
#   --dry-run prints the counts and writes nothing
#   an estate that lists no removal: nothing to do
#   listed under context_removals: the run removes the context, its documents and every row holding its key; the other contexts keep their counts
#   a second run says "already removed" and exits 0
#
# REMOVE_CTX names another copy of the step, so each check can be seen red against a broken one.
# BENCH ONLY: it writes rows and removes them; require_bench refuses anywhere else.
set -uo pipefail

REPO=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
REMOVE_CTX=${REMOVE_CTX:-$REPO/setup/23-remove-context.php}
C=zzgone

. "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
require_repo
require_bench

echo "a context is removed ($C)"
# The estate files are read by the ground's PHP, which on staging is the container's: so they live in this
# checkout (mounted at the same path there) and are readable by its web user, as jump-slot.sh's fixtures are.
# A host mktemp under /tmp is invisible to the container, and every run refused "not readable".
TMP=$(mktemp -d -p "$REPO/tests" remove-context-suite.XXXXXX 2>/dev/null) || {
  echo "REFUSING TO RUN: cannot create a fixture directory under $REPO/tests — the ground's PHP reads there, this user cannot write there." >&2; exit 2; }
chmod 755 "$TMP"; trap 'cleanup; rm -rf "$TMP"' EXIT
cleanup() {
  q "DELETE FROM modx_site_content WHERE context_key='$C' OR alias='zzgone-leaner';
     DELETE FROM modx_context_setting WHERE context_key='$C'; DELETE FROM modx_access_context WHERE target='$C';
     DELETE FROM modx_context WHERE \`key\`='$C';" 2>/dev/null
}
printf '{"contexts": {"platform": {}}}\n' > "$TMP/without.json"
printf '{"contexts": {"platform": {}}, "context_removals": ["%s"]}\n' "$C" > "$TMP/listed.json"
printf '{"contexts": {"platform": {}, "%s": {}}}\n' "$C" > "$TMP/declared.json"
chmod 644 "$TMP"/*.json
run() { modx_php -- "$MODX_ROOT" "$@" < "$REMOVE_CTX" 2>&1; }
rows() { q "SELECT (SELECT COUNT(*) FROM modx_context WHERE \`key\`='$C') + (SELECT COUNT(*) FROM modx_site_content WHERE context_key='$C')
            + (SELECT COUNT(*) FROM modx_context_setting WHERE context_key='$C') + (SELECT COUNT(*) FROM modx_access_context WHERE target='$C');"; }
others() { q "SELECT GROUP_CONCAT(CONCAT(context_key,'=',n) ORDER BY context_key) FROM (SELECT context_key, COUNT(*) n FROM modx_site_content WHERE context_key<>'$C' GROUP BY context_key) x;"; }

cleanup
# A page is made by copying a row MODx itself wrote, so every column it requires is filled.
SEED=$(q "SELECT id FROM modx_site_content WHERE context_key='platform' AND deleted=0 ORDER BY id LIMIT 1;")
page() {   # alias, context, parent
  q "CREATE TEMPORARY TABLE zzgone_t AS SELECT * FROM modx_site_content WHERE id=$SEED;
     ALTER TABLE zzgone_t MODIFY id INT NULL;
     UPDATE zzgone_t SET id=NULL, alias='$1', uri='$1', pagetitle='$1', context_key='$2', parent=$3, published=0, content='';
     INSERT INTO modx_site_content SELECT * FROM zzgone_t;"
}
q "INSERT INTO modx_context (\`key\`, name, description, \`rank\`) VALUES ('$C', 'Gone', '', 99);
   INSERT INTO modx_context_setting (context_key, \`key\`, value, xtype, namespace, area, editedon) VALUES ('$C', 'site_name', 'Gone', 'textfield', 'core', '', NOW());
   INSERT INTO modx_access_context (target, principal_class, principal, authority, policy) VALUES ('$C', 'MODX\\\\Revolution\\\\modUserGroup', 0, 9999, 0);"
page zzgone-parent "$C" 0
PARENT=$(q "SELECT id FROM modx_site_content WHERE alias='zzgone-parent';")
page zzgone-child "$C" "$PARENT"
START=$(rows); BEFORE=$(others)
check "$([ "$START" = 5 ] && echo 1 || echo 0)" "the throwaway context is in place (5 rows hold its key)" "rows: $START"

out=$(run "$TMP/declared.json" "$C"); rc=$?
check "$([ $rc = 1 ] && [ "$(has "$out" 'still declares')" = 1 ] && [ "$(rows)" = "$START" ] && echo 1 || echo 0)" "declared in the estate: refused, nothing written" "rc=$rc $out"

page zzgone-leaner platform "$PARENT"
out=$(run "$TMP/without.json" "$C"); rc=$?
check "$([ $rc = 1 ] && [ "$(has "$out" 'zzgone-leaner')" = 1 ] && [ "$(rows)" = "$START" ] && echo 1 || echo 0)" "a page of another context under it: refused, the page named, nothing written" "rc=$rc $out"
q "DELETE FROM modx_site_content WHERE alias='zzgone-leaner';"

out=$(run "$TMP/without.json" "$C" --dry-run); rc=$?
check "$([ $rc = 0 ] && [ "$(has "$out" '2 document(s)')" = 1 ] && [ "$(rows)" = "$START" ] && echo 1 || echo 0)" "--dry-run prints the counts and writes nothing" "rc=$rc $out"

out=$(run "$TMP/without.json"); rc=$?
check "$([ $rc = 0 ] && [ "$(has "$out" 'nothing to do')" = 1 ] && [ "$(rows)" = "$START" ] && echo 1 || echo 0)" "an estate that lists no removal: nothing to do, nothing written" "rc=$rc $out"

out=$(run "$TMP/listed.json"); rc=$?
check "$([ $rc = 0 ] && [ "$(has "$out" 'removed context')" = 1 ] && echo 1 || echo 0)" "listed under context_removals, with no key given: the run removes the context" "rc=$rc $out"
check "$([ "$(rows)" = 0 ] && echo 1 || echo 0)" "no row holds its key afterwards" "rows left: $(rows)"
check "$([ "$(others)" = "$BEFORE" ] && echo 1 || echo 0)" "every other context keeps its document count" "before $BEFORE / after $(others)"

out=$(run "$TMP/without.json" "$C"); rc=$?
check "$([ $rc = 0 ] && [ "$(has "$out" 'already removed')" = 1 ] && echo 1 || echo 0)" "a second run says already removed, exit 0" "rc=$rc $out"

summary
