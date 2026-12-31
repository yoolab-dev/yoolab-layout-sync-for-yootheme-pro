#!/usr/bin/env bash
# shellcheck disable=SC2016  # JS/PHP code in single quotes is intentional
# History panel in the real customizer: list, filters, named versions, restore through the
# UIkit modal (library item and page/article layout). TARGET=wordpress (default), joomla or joomla54.
# Touches only its own items: library `lse2e-panel`, page `lse2e-panel` (WP) / article
# `lse2e-page` (Joomla); all removed at the end.
set -euo pipefail

# shellcheck source=tests/e2e/suite.sh
source "$(dirname "${BASH_SOURCE[0]}")/suite.sh"
S="lse2e-panel-$TARGET-$BROWSER"
ITEM=lse2e-panel

# shellcheck disable=SC2329  # not every suite step uses it
pw() { step "$S" "$@"; }
js() { eval_in "$S" "$1"; }

# History as CSV (id,when,kind,item,name,action,author,label), newest first.
history() {
  if [[ "$PLATFORM" == joomla ]]; then joomla layoutsync:list --item="$1" --limit="${2:-10}" --format=csv; else wp layoutsync list --item="$1" --limit="${2:-10}" --format=csv; fi
}
lib_name() {
  if [[ "$PLATFORM" == joomla ]]; then
    db "SELECT JSON_EXTRACT(custom_data, '\$.library.\"$ITEM\".name') FROM #__extensions WHERE element = 'yootheme' AND folder = 'system'"
  else
    wp eval 'echo json_encode(json_decode(get_option("yootheme"), true)["library"]["lse2e-panel"]["name"] ?? null), "\n";'
  fi
}
# Stored Layout Sync settings as JSON ('' when never saved).
settings_raw() {
  if [[ "$PLATFORM" == joomla ]]; then db "SELECT params FROM #__extensions WHERE element = 'layoutsync' AND folder = 'system'"; else wp option get layoutsync_settings --format=json || true; fi
}
# shellcheck disable=SC2329  # invoked by the EXIT trap
settings_put() {   # restores the raw value captured before the run
  if [[ "$PLATFORM" == joomla ]]; then
    db "UPDATE #__extensions SET params = '${1//\'/\'\'}' WHERE element = 'layoutsync' AND folder = 'system'"
  elif [[ -z "$1" ]]; then wp option delete layoutsync_settings >/dev/null || true
  else ENVS=(-e "LS_RAW=$1"); wp eval 'update_option("layoutsync_settings", json_decode(getenv("LS_RAW"), true), false);' >/dev/null; ENVS=()
  fi
}
page_body() {
  if [[ "$PLATFORM" == joomla ]]; then db "SELECT \`fulltext\` FROM #__content WHERE id = $PAGE"; else wp post get "$PAGE" --field=post_content; fi
}
layout() { echo '{"type":"layout","children":[{"type":"section","name":"Panel Section","props":{},"children":[{"type":"row","children":[{"type":"column","props":{"width_medium":"1-1"},"children":[{"type":"text","props":{"content":"<p>'"$1"'</p>"}}]}]}]}]}'; }
# Saves a page layout the way the platform's builder save does (WordPress: wp_update_post, which
# fires the same hook; Joomla: YOOtheme's page route from the logged-in tab).
page_save() {
  if [[ "$PLATFORM" == joomla ]]; then
    js "(() => { const page = btoa(unescape(encodeURIComponent(JSON.stringify({id: $PAGE, content: $(layout "$1"), collision: {contentHash: ''}}))));
      return yootheme.http('page').post({page, overwrite: 1}).json(r => String(r.id)).catch(e => 'ERR ' + e.status); })()" >/dev/null
  else
    ENVS=(-e "LS_BODY=<!-- $(layout "$1") -->"); wp eval "wp_update_post(['ID' => $PAGE, 'post_content' => getenv('LS_BODY')]);" >/dev/null; ENVS=()
  fi
}
# shellcheck disable=SC2329  # invoked by cleanup
lib() { js "yootheme.http('builder/library')$1.res(r => String(r.status)).catch(e => 'ERR ' + e.status)"; }
# The list has its answer from the server: no spinner in the panel.
LISTED='(() => { const panel = document.querySelector("[data-settings-toggle]")?.parentElement; return !!panel && !panel.querySelector(":scope > [uk-spinner]"); })()'
open_panel() {
  open_customizer "$S"
  code "$S" "
    for (const name of ['Settings', 'History']) await page.getByRole('link', {name, exact: true}).first().click({timeout: 15000});
    await page.waitForFunction($(quote "$LISTED"), null, {timeout: 15000});" >/dev/null || echo "  ! the History panel did not open"
}
choose_kind() { echo "(() => { const s = document.querySelector('[data-filter=kind]'); s.value = '$1'; s.dispatchEvent(new Event('change')); })()"; }
row() { echo "[...document.querySelectorAll('[data-event]')].find(r => r.dataset.event === '$1')"; }

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  [[ -z "${SETTINGS_BEFORE+x}" ]] || settings_put "$SETTINGS_BEFORE"
  [[ "$(lib_name)" =~ ^(null|NULL)?$ ]] || lib ".query({id: '$ITEM'}).delete()" >/dev/null
  if [[ "$PLATFORM" == joomla ]]; then
    compose exec -T "$TARGET" sh -c 'php /tmp/lse2e-fixture.php delete; rm -f /tmp/lse2e-fixture.php' >/dev/null 2>&1 || true
  else
    wp eval 'foreach (get_posts(["post_type" => "page", "name" => "lse2e-panel", "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);' >/dev/null || true
  fi
  browser_close "$S"
}
trap cleanup EXIT

SETTINGS_BEFORE="$(settings_raw)"
echo "== login and fixtures ($PLATFORM)"
browser_open "$S"
sign_in "$S" admin "$PASS"
if [[ "$PLATFORM" == joomla ]]; then
  put_file joomla-fixture.php /tmp/lse2e-fixture.php
  PAGE=$(php_file /tmp/lse2e-fixture.php | awk '{print $2}')
else
  ENVS=(-e "LS_BODY=<!-- $(layout 'Panel v1') -->")
  PAGE=$(wp eval 'foreach (get_posts(["post_type" => "page", "name" => "lse2e-panel", "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);
    echo wp_insert_post(["post_type" => "page", "post_status" => "publish", "post_name" => "lse2e-panel", "post_title" => "LS E2E Panel", "post_content" => getenv("LS_BODY")]), "\n";' | tail -1)
  ENVS=()
fi
open_customizer "$S"

# Library item: added, changed (named "E2E Panel v2"), deleted. Page: v2, then v3.
js "(async () => {
  const library = () => yootheme.http('builder/library');
  for (const name of ['E2E Panel v1', 'E2E Panel v2']) await library().post({id: '$ITEM', element: {name, type: 'layout', children: []}}).res();
  await library().query({id: '$ITEM'}).delete().res(); })()" >/dev/null
page_save 'Panel v2'
page_save 'Panel v3'
H=$(history "$ITEM")
ADDED=$(grep -m1 ',added,' <<<"$H" | cut -d, -f1)
DELETED=$(grep -m1 ',deleted,' <<<"$H" | cut -d, -f1)
PAGE_V2=$(history "$PAGE" | grep ',changed,' | tail -1 | cut -d, -f1)
check "fixtures recorded" "$(cut -d, -f6 <<<"$H" | tr '\n' ' ')" "deleted changed added"

echo "== X1 Settings > History lists the saves"
open_panel
check "X1 panel" "$(js '() => String(document.querySelectorAll("[data-group]").length > 0)')" "true"
check "X1 our deletion listed" "$(js "() => $(row "$DELETED")?.innerText ?? ''")" "Library: E2E Panel v2"

echo "== X2 filters: kind, then one item"
check "X2 kind=library only" "$(after "$S" "$(choose_kind library)" "$LISTED" '() => [...new Set([...document.querySelectorAll("[data-event] a.uk-link-reset")].map(a => a.textContent.split(":")[0]))].join(",")')" "Library"
# A click on the title of an event filters the list to that item.
check "X2 only this item" "$(after "$S" '[...document.querySelectorAll("[data-event] a.uk-link-reset")].find(a => a.textContent.includes("E2E Panel v2")).click()' "$LISTED" '() => document.querySelector("[data-filter-clear]")?.parentElement.innerText ?? ""')" "Only: Library: E2E Panel v2"
# History persists across runs, so compare with the CLI count for the same item.
check "X2 every event of the item" "$(js '() => String(document.querySelectorAll("[data-event]").length)')" "$(history "$ITEM" 100 | tail -n +2 | grep -c ,)"

echo "== X3 name a version (UIkit prompt)"
after "$S" "$(row "$ADDED").querySelector('[data-name-version]').click()" 'document.querySelector(".uk-modal.uk-open input")' >/dev/null
check "X3 label shown" "$(after "$S" '() => { const i = document.querySelector(".uk-modal.uk-open input"); i.value = "LS E2E named"; i.dispatchEvent(new Event("input")); i.form.requestSubmit(); }' "$(row "$ADDED")?.querySelector('[data-label]')" "$(row "$ADDED").querySelector('[data-label]').textContent")" "LS E2E named"
check "X3 label stored" "$(history "$ITEM" | grep "^$ADDED,")" "LS E2E named"

CONFIRMABLE='document.querySelector("[data-layout-sync-confirm]")?.disabled === false' # the preview is there
# What closing the dialog costs: UIkit hides it once, no script fails, and the page is no longer held as "a dialog is open".
WATCH_CLOSE='(() => { const w = (window.lsClose ??= (() => { const w = {}; document.addEventListener("hide", e => e.target.matches?.("[data-layout-sync-modal]") && w.hide++, true); window.addEventListener("error", () => w.errors++); return w; })()); w.hide = w.errors = 0; })()'
CLOSED='() => `${window.lsClose.hide} hide, ${window.lsClose.errors} script errors, page ${document.documentElement.classList.contains("uk-modal-page") ? "held" : "free"}`'
echo "== X4 bring back the deleted item through the modal"
check "X4 modal title" "$(after "$S" "$(row "$DELETED").querySelector('[data-restore]').click()" "$CONFIRMABLE" '() => document.querySelector("[data-layout-sync-modal] .uk-modal-title")?.textContent ?? ""')" "Bring back: Library: E2E Panel v2"
check "X4 preview" "$(js '() => document.querySelector("[data-layout-sync-preview]")?.innerText ?? ""')" "E2E Panel v2"
check "X4 stays open while restoring" "$(js "() => { $WATCH_CLOSE; const d = document.querySelector('[data-layout-sync-modal]'); d.querySelector('[data-layout-sync-confirm]').click(); window.UIkit.modal(d).hide(); return String(d.classList.contains('uk-open')) }")" "true"
check "X4 closed after it" "$(after "$S" 1 "document.querySelector('[data-layout-sync-restored]') && !document.querySelector('[data-layout-sync-modal]') && $LISTED" 'String(!document.querySelector("[data-layout-sync-modal].uk-open"))')" "true"
check "X4 closed once, cleanly" "$(js "$CLOSED")" "1 hide, 0 script errors, page free"
check "X4 reload offered" "$(js '() => document.querySelector("[data-layout-sync-restored]")?.innerText ?? ""')" 'Restored "Library: E2E Panel v2"'
check "X4 live value back" "$(lib_name)" '"E2E Panel v2"'
check "X4 restored event" "$(history "$ITEM" | sed -n 2p)" ",restored,"

echo "== X5 restore a page layout from the panel (web context)"
after "$S" 'document.querySelector("[data-filter-clear]")?.click()' "$LISTED" >/dev/null
after "$S" "$(choose_kind page)" "$LISTED" >/dev/null
check "X5 preview v3 → v2" "$(after "$S" "$(row "$PAGE_V2").querySelector('[data-restore]').click()" "$CONFIRMABLE" '() => document.querySelector("[data-layout-sync-preview]")?.innerText ?? ""')" "Panel v3"
check "X5 closed once, cleanly, a second time in the same page" "$(after "$S" "() => { $WATCH_CLOSE; document.querySelector('[data-layout-sync-confirm]').click(); }" "document.querySelector('[data-layout-sync-restored]')?.innerText.includes('Page: ') && !document.querySelector('[data-layout-sync-modal]') && $LISTED" "$CLOSED")" "1 hide, 0 script errors, page free"
BODY="$(page_body)"
check "X5 page has v2" "$BODY" "Panel v2"
lacks "X5 page no longer v3" "$BODY" "Panel v3"
check "X5 one restored event" "$(history "$PAGE" | sed -n 2p)" ",restored,"
check "X5 no duplicate event from the save hook" "$(history "$PAGE" | sed -n 3p)" ",changed,"

echo "== X6 the Reload button reloads the customizer"
check "X6 customizer back" "$(after "$S" '() => { window.before = true; document.querySelector("[data-reload]").click(); }' '!window.before && typeof window.yootheme?.http === "function" && document.readyState === "complete"' 'typeof window.yootheme.http' 60)" "function"

echo "== X7 settings: save from the panel, clipboard and guard off after a reload, back on"
change_settings() { # <object>: types into the panel's form like a user and saves; prints the note below it
  after "$S" "() => {
    for (const [key, value] of Object.entries($1)) {
      const i = document.querySelector('[data-setting=' + key + ']');
      if (i.type === 'checkbox') { i.checked = value; i.dispatchEvent(new Event('change')); } else { i.value = value; i.dispatchEvent(new Event('input')); }
    }
    document.querySelector('[data-settings-save]').click(); }" 'document.querySelector("[data-settings-note]")' 'document.querySelector("[data-settings-note]").textContent'
}
open_settings() {
  open_panel
  after "$S" 'document.querySelector("[data-settings-toggle]").click()' 'document.querySelector("[data-setting=keep]")' >/dev/null
}
on_page() { js '() => JSON.stringify({clipboard: !!window.yootheme?.customizer?.layoutSyncClipboard, guard: JSON.stringify(window.yootheme?.customizer ?? {}).includes("\"layout_sync\"")})'; }
if [[ "$PLATFORM" == joomla ]]; then settings_put '{}'; else settings_put ''; fi # another test may have saved some
check "X7 defaults active" "$(on_page)" '{"clipboard":true,"guard":true}'
open_settings
check "X7 form shows defaults" "$(js '() => ["keep","days","clipboard","guard","delete_on_uninstall"].map(k => { const i = document.querySelector(`[data-setting=${k}]`); return i.type === "checkbox" ? i.checked : i.value }).join(",")')" "50,90,true,true,false"
check "X7 saved note" "$(change_settings '{keep: 20, clipboard: false, guard: false}')" "Saved."
STORED="$(settings_raw | tr -d ' ')"
check "X7 stored keep" "$STORED" '"keep":20'
check "X7 stored clipboard off" "$STORED" '"clipboard":'
lacks "X7 stored clipboard not true" "$STORED" '"clipboard":true'
check "X7 out-of-range clamped by the server" "$(js "yootheme.http('layout-sync/settings/save').post({settings: {keep: 1, days: 99999}}).json(s => s.keep + ',' + s.days)")" "5,3650"
open_settings
check "X7 off after reload" "$(on_page)" '{"clipboard":false,"guard":false}'
check "X7 form reloaded" "$(js '() => document.querySelector("[data-setting=guard]").checked + "," + document.querySelector("[data-setting=keep]").value')" "false,5"
change_settings '{keep: 50, days: 90, clipboard: true, guard: true}' >/dev/null
open_panel
check "X7 back on after reload" "$(on_page)" '{"clipboard":true,"guard":true}'

exit "$fail"
