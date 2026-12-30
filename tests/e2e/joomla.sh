#!/usr/bin/env bash
# Joomla e2e on the lab (TARGET=joomla or joomla54), plugin installed and enabled.
# Writes go through YOOtheme's own routes from a logged-in customizer tab (`yootheme.http`), so the
# real web path records them; checks use the Joomla console (`layoutsync:*`) and the database.
# Touches only its own items: library `lse2e-*` and the article `lse2e-page` (created and removed).
set -euo pipefail

# shellcheck source=tests/e2e/suite.sh
source "$(dirname "${BASH_SOURCE[0]}")/suite.sh"
S="lsj-e2e-$TARGET-$BROWSER"

J() { joomla "$@"; }
# shellcheck disable=SC2329  # not every suite step uses it
pw() { step "$S" "$@"; }
js() { eval_in "$S" "$1"; }
last_id() { J layoutsync:list --item="$1" --limit=1 --format=csv | sed -n 2p | cut -d, -f1; }
actions() { J layoutsync:list --item="$1" --format=csv | cut -d, -f6 | tr '\n' ' '; }
lib() { db "SELECT JSON_EXTRACT(custom_data, '\$.library.\"$1\".name') FROM #__extensions WHERE element = 'yootheme' AND folder = 'system'"; }
lib_set() { js "yootheme.http('builder/library').post({id: '$1', element: $2}).res(r => String(r.status)).catch(e => 'ERR ' + e.status)"; }
lib_del() { js "yootheme.http('builder/library').query({id: '$1'}).delete().res(r => String(r.status)).catch(e => 'ERR ' + e.status)"; }
layout() { echo "{type: 'layout', children: [{type: 'section', name: 'E2E Section', props: {}, children: [{type: 'row', children: [{type: 'column', props: {width_medium: '1-1'}, children: [{type: 'text', props: {content: '<p>$1</p>'}}]}]}]}]}"; }
# Saves an article layout like the builder's "Save Layout" (overwrite: skip the collision check).
page_save() {
  js "(() => { const page = btoa(unescape(encodeURIComponent(JSON.stringify({id: $1, content: $(layout "$2"), collision: {contentHash: ''}}))));
    return yootheme.http('page').post({page, overwrite: 1}).json(r => String(r.id)).catch(e => 'ERR ' + e.status); })()"
}

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  local id
  for id in lse2e-a lse2e-probe; do [[ "$(lib "$id")" == NULL ]] || lib_del "$id" >/dev/null; done
  php_file /tmp/lse2e-fixture.php delete >/dev/null 2>&1 || true
  compose exec -T "$TARGET" rm -f /tmp/lse2e-fixture.php
  browser_close "$S"
}
trap cleanup EXIT

echo "== J0 install: tables, schema version, console commands"
check "J0 tables" "$(db "SHOW TABLES LIKE '#__layoutsync%'" | sed 's/^.*_layoutsync_//' | paste -sd' ')" "blobs events state"
check "J0 schema" "$(db "SELECT s.version_id FROM #__schemas s JOIN #__extensions e USING (extension_id) WHERE e.element = 'layoutsync' AND e.folder = 'system'")" "0.1.0"
check "J0 commands" "$(J list | grep -c 'layoutsync:')" "5"

browser_open "$S"
sign_in "$S" admin "$PASS"
open_customizer "$S"

echo "== J1 library item through YOOtheme's route: added, changed, deleted"
check "J1 add" "$(lib_set lse2e-a "{name: 'E2E A', type: 'layout', children: []}")" "200"
lib_set lse2e-a "$(layout 'E2E A v2' | sed "s/^{type/{name: 'E2E A v2', type/")" >/dev/null
lib_del lse2e-a >/dev/null
check "J1 events" "$(actions lse2e-a)" "action deleted changed added"
check "J1 author" "$(J layoutsync:list --item=lse2e-a --limit=1 --format=csv | sed -n 2p | cut -d, -f7)" "Admin"
DEL=$(last_id lse2e-a)

echo "== J2 console restore of the deleted item (--before), then undo"
check "J2 restore" "$(J layoutsync:restore "$DEL" --before)" "Restored library 'E2E A v2'"
check "J2 live" "$(lib lse2e-a)" '"E2E A v2"'
check "J2 restored event" "$(actions lse2e-a)" "action restored deleted changed added"
check "J2 restored without a user" "$(J layoutsync:list --item=lse2e-a --limit=1 --format=csv | sed -n 2p | cut -d, -f7)" "unknown user"
J layoutsync:restore "$(last_id lse2e-a)" --before >/dev/null
check "J2 undo" "$(lib lse2e-a)" "NULL"

echo "== J3 preview a restore"
ADDED=$(grep -m1 ',added,' <<<"$(J layoutsync:list --item=lse2e-a --format=csv)" | cut -d, -f1)
lib_set lse2e-a "$(layout 'E2E A v3' | sed "s/^{type/{name: 'E2E A v3', type/")" >/dev/null
SHOW="$(J layoutsync:show "$DEL" --before)"
check "J3 show name" "$SHOW" "name: E2E A v3 → E2E A v2"
check "J3 show tree" "$SHOW" 'Section “E2E Section” › Row 1 › Column 1 › Text 1 · content: E2E A v3 → E2E A v2'
lib_del lse2e-a >/dev/null

echo "== J4 article layout through YOOtheme's page route"
put_file joomla-fixture.php /tmp/lse2e-fixture.php
ART=$(php_file /tmp/lse2e-fixture.php | awk '{print $2}')
check "J4 save" "$(page_save "$ART" 'E2E text v2')" "$ART"
check "J4 event" "$(J layoutsync:list --kind=page --item="$ART" --format=csv | sed -n 2p)" "page,$ART,\"LS E2E Page\",changed,Admin"
page_save "$ART" 'E2E text v2' >/dev/null
check "J4 same layout: no new event" "$(J layoutsync:list --kind=page --item="$ART" --format=csv | wc -l)" "2"
PAGE=$(J layoutsync:list --kind=page --item="$ART" --limit=1 --format=csv | sed -n 2p | cut -d, -f1)
check "J4 show" "$(J layoutsync:show "$PAGE" --before)" "content: E2E text v2 → E2E text v1"
check "J4 console restore refused" "$(J layoutsync:restore "$PAGE" --before)" "cannot be restored from the console"

echo "== J5 label and prune"
J layoutsync:label "$ADDED" "LS E2E keep" >/dev/null
check "J5 label" "$(J layoutsync:list --item=lse2e-a --format=csv | grep "^$ADDED,")" "LS E2E keep"
check "J5 prune" "$(J layoutsync:prune)" "Pruned"
check "J5 labelled kept" "$(J layoutsync:list --item=lse2e-a --format=csv | grep -c "^$ADDED,")" "1"
J layoutsync:label "$ADDED" "" >/dev/null

echo "== J6 site still renders"
check "J6 front" "$(curl -s -o /dev/null -w '%{http_code}' "$SITE/")" "200"

exit "$fail"
