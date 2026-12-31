#!/usr/bin/env bash
# shellcheck disable=SC2016  # JS/PHP code in single quotes is intentional
# What a restore may not do, tried in the real customizer by a user who is not the site's administrator
# (TARGET: wordpress, the default, or any other site of the lab):
#   - Yoolab White Label running: its client may not restore a setting kept for the agency (`webp`), may
#     restore any other, and the agency may restore both;
#   - that user may not change Layout Sync's settings (they decide how long the history is kept);
#   - Joomla: the history of an article in a category closed to that user stays closed once the article is
#     deleted for good, when its own rules are gone.
# Touches only: the setting `webp` (put back), `layoutsync_e2e`, the user `lse2e-client` and, on Joomla, the
# category `lse2e-closed` and the article `lse2e-rights`; all removed at the end.
# Needs gh, once, to download White Label.
set -euo pipefail

# shellcheck source=tests/e2e/suite.sh
source "$(dirname "${BASH_SOURCE[0]}")/suite.sh"
CLIENT_PASS="$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 24 || true)"
A="lse2e-agency-$TARGET-$BROWSER"
C="lse2e-client-$TARGET-$BROWSER"
fixture() { php_file /tmp/lse2e-rights.php "$@"; }
js() { eval_in "$1" "$2"; }

# White Label's released package, installed for this suite and removed again.
wl=0.6.0
package="$root/.playwright/yoolab-white-label-for-yootheme-pro-$PLATFORM-$wl.zip"
exec {lock}>"$root/.playwright/white-label.lock"
flock "$lock" # two sites may want the same file
[[ -f "$package" ]] || gh release download "v$wl" --repo yoolab-dev/yoolab-white-label-for-yootheme-pro --dir "$root/.playwright" --pattern "*-$PLATFORM-$wl.zip" >/dev/null
exec {lock}>&-
white_label() { # <on|off>
  if [[ "$PLATFORM" == wordpress && "$1" == on ]]; then
    compose cp "$package" "$TARGET:/var/www/html/white-label.zip" >/dev/null 2>&1
    wp plugin install /var/www/html/white-label.zip --force --activate >/dev/null
    compose exec -T "$TARGET" rm -f white-label.zip
  elif [[ "$PLATFORM" == wordpress ]]; then wp plugin uninstall yoolab-white-label-for-yootheme-pro --deactivate >/dev/null
  elif [[ "$1" == on ]]; then
    compose cp "$package" "$TARGET:/var/www/html/tmp/white-label.zip" >/dev/null 2>&1
    compose exec -T "$TARGET" chown www-data: tmp/white-label.zip
    joomla extension:install --path=tmp/white-label.zip -n >/dev/null
    db "UPDATE #__extensions SET enabled = 1 WHERE element = 'whitelabel' AND folder = 'system'"
  else joomla extension:remove "$(db "SELECT extension_id FROM #__extensions WHERE element = 'whitelabel' AND folder = 'system'")" -n >/dev/null; fi
}
# Joomla names a setting after its template style.
key() { if [[ "$PLATFORM" == joomla ]]; then echo "$STYLE:$1"; else echo "$1"; fi; }
# Layout Sync's own routes, as the panel calls them: prints the JSON answer or "ERR <status>".
route() { js "$1" "yootheme.http('layout-sync/$2').post($3).json(r => JSON.stringify(r)).catch(e => 'ERR ' + e.status)"; }
config() { # the stored theme settings as JSON
  if [[ "$PLATFORM" == joomla ]]; then compose exec -T db mariadb -uroot -plab-local "${database[$TARGET]}" -N --raw -e "SELECT JSON_UNQUOTE(JSON_EXTRACT(params, '\$.config')) FROM $(prefix "$TARGET")template_styles WHERE id = $STYLE"; else wp eval 'echo get_theme_mod("config"), "\n";'; fi
}
stored() { config | jq -c ".$1"; }
# The agency changes settings in the customizer: merges the given object into the stored config and saves it.
save() { js "$A" "yootheme.http('customizer').post({config: Object.assign($(config), $1)}).res(r => String(r.status)).catch(e => 'ERR ' + e.status)"; }
last_id() { if [[ "$PLATFORM" == joomla ]]; then joomla layoutsync:list --item="$1" --limit=1 --format=csv; else wp layoutsync list --item="$1" --limit=1 --format=csv; fi | sed -n 2p | cut -d, -f1; }

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  local drop
  drop="yootheme.http('customizer').post({config: (c => { delete c.layoutsync_e2e; $1 return c; })($(config))}).res(r => String(r.status)).catch(e => 'ERR ' + e.status)"
  [[ -z "${START:-}" ]] || js "$A" "$drop" >/dev/null
  if [[ "$PLATFORM" == joomla ]]; then fixture delete >/dev/null || true; compose exec -T "$TARGET" rm -f /tmp/lse2e-rights.php; else wp user delete lse2e-client --yes >/dev/null || true; fi
  browser_close "$A"; browser_close "$C"
  white_label off || true
}
white_label on
START="$(stored webp)"
if [[ "$START" == null ]]; then trap 'cleanup "delete c.webp;"' EXIT; else trap 'cleanup "c.webp = $START;"' EXIT; fi

if [[ "$PLATFORM" == joomla ]]; then
  put_file joomla-rights-fixture.php /tmp/lse2e-rights.php
  ART="$(fixture create "$CLIENT_PASS" | awk '/^article/ {print $2}')"
  [[ -n "$ART" ]] || { echo "FAIL fixture: $(fixture create "$CLIENT_PASS")"; exit 1; }
else
  wp user delete lse2e-client --yes >/dev/null || true # of a stopped run
  wp user create lse2e-client lse2e-client@example.test --role=editor --user_pass="$CLIENT_PASS" >/dev/null
  wp user add-cap lse2e-client edit_theme_options >/dev/null
fi
{ browser_open "$A"; sign_in "$A" admin "$PASS"; open_customizer "$A"; } & first=$!
browser_open "$C"; sign_in "$C" lse2e-client "$CLIENT_PASS"; open_customizer "$C"
wait "$first"

echo "== R1 White Label: the agency switches off WebP and changes another setting"
check "R1 save on" "$(save '{webp: true, layoutsync_e2e: {v: 1}}')" "200"
check "R1 save off" "$(save '{webp: false, layoutsync_e2e: {v: 2}}')" "200"
AGENCY="$(last_id "$(key webp)")"
OTHER="$(last_id "$(key layoutsync_e2e)")"
check "R1 stored" "$(stored webp) $(stored layoutsync_e2e.v)" "false 2"

echo "== R2 the client cannot bring WebP back through the history, but restores the other setting"
check "R2 not offered" "$(route "$C" history "{item: '$(key webp)'}" | jq -c '[.groups[].events[].canRestore] | unique')" "[false]"
check "R2 refused" "$(route "$C" restore "{id: $AGENCY, side: 'before'}")" "ERR 403"
check "R2 still off" "$(stored webp)" "false"
check "R2 other setting" "$(route "$C" restore "{id: $OTHER, side: 'before'}")" '"restored":{'
check "R2 other setting stored" "$(stored layoutsync_e2e.v)" "1"

check "R2 cannot change how long the history is kept" "$(route "$C" settings/save "{settings: {}}")" "ERR 403"

echo "== R3 the agency restores it"
check "R3 restore" "$(route "$A" restore "{id: $AGENCY, side: 'before'}")" '"restored":{'
check "R3 stored" "$(stored webp)" "true"

if [[ "$PLATFORM" == joomla ]]; then
  echo "== R4 article in a category closed to the client: closed while it exists, and after it is deleted"
  LAYOUT="{type: 'layout', children: [{type: 'section', children: [{type: 'row', children: [{type: 'column', children: [{type: 'text', props: {content: 'LS-E2E-CLOSED'}}]}]}]}]}"
  check "R4 save" "$(js "$A" "yootheme.http('page').post({page: btoa(JSON.stringify({id: $ART, content: $LAYOUT, collision: {contentHash: ''}})), overwrite: 1}).json(r => String(r.id)).catch(e => 'ERR ' + e.status)")" "$ART"
  PAGE="$(last_id "$ART")"
  check "R4 existing: not listed" "$(route "$C" history "{kind: 'page', item: '$ART'}" | jq -c .groups)" "[]"
  check "R4 existing: refused" "$(route "$C" preview "{id: $PAGE, side: 'after'}")" "ERR 403"
  fixture trash-article >/dev/null
  check "R4 deleted: not listed" "$(route "$C" history "{kind: 'page', item: '$ART'}" | jq -c .groups)" "[]"
  check "R4 deleted: refused" "$(route "$C" preview "{id: $PAGE, side: 'after'}")" "ERR 403"
  check "R4 deleted: administrator still sees it" "$(route "$A" preview "{id: $PAGE, side: 'after'}")" "changes"
fi

exit "$fail"
