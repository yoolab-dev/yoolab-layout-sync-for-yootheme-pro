#!/usr/bin/env bash
# shellcheck disable=SC2016  # JS/PHP code in single quotes is intentional
# What a restore may not do, tried in the real customizer by a user who is not the site's administrator
# (PLATFORM=wordpress, default, or joomla):
#   - Yoolab White Label running: its client may not restore a setting kept for the agency (`webp`), may
#     restore any other, and the agency may restore both;
#   - that user may not change Layout Sync's settings (they decide how long the history is kept);
#   - Joomla: the history of an article in a category closed to that user stays closed once the article is
#     deleted for good, when its own rules are gone.
# Touches only: the setting `webp` (put back), `layoutsync_e2e`, the user `lse2e-client` and, on Joomla, the
# category `lse2e-closed` and the article `lse2e-rights`; all removed at the end.
# Needs: page-builder sandbox, Layout Sync and White Label active, playwright-cli.
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
PB="${PB:-$(cd "$HERE/../../../page-builder" && pwd)}"
PW="${PW:-$HOME/.claude/node_modules/.bin/playwright-cli}"
PLATFORM="${PLATFORM:-wordpress}"
PASS="${ADMIN_PASSWORD:-yootheme-local-123}"
LAB="${LAB:-yootheme-lab}"
CLIENT_PASS="$(tr -dc 'A-Za-z0-9' </dev/urandom | head -c 24 || true)"
A="lse2e-agency-$PLATFORM"
C="lse2e-client-$PLATFORM"
fail=0

joomla() { docker exec -u www-data "$LAB-joomla-1" php /var/www/html/cli/joomla.php "$@" 2>&1; }
sql() { docker exec "$LAB-joomla-db-1" mariadb -uapp -papp-local joomla -N -e "$1"; }
fixture() { docker exec "$LAB-joomla-1" php /tmp/lse2e-rights.php "$@"; }
wp() { (cd "$PB/sandbox" && docker compose run --rm -T wp-cli wp --user=admin "$@" 2>/dev/null); }
check() { if [[ "$2" == *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: got [$2], want [$3]"; fail=1; fi; }

if [[ "$PLATFORM" == joomla ]]; then
  LOGIN="${JOOMLA_URL:-http://localhost:8090}/administrator/index.php"
  STYLE="$(sql "SELECT id FROM joom_template_styles WHERE template = 'yootheme' AND client_id = 0 ORDER BY home DESC, id LIMIT 1")"
  CUSTOMIZER="$LOGIN?option=com_ajax&p=customizer&templateStyle=$STYLE&format=html"
  FIELDS=('#mod-login-username' '#mod-login-password' '#btn-login-submit')
else
  SITE="${WP_URL:-http://localhost:8080}"
  LOGIN="$SITE/wp-login.php"
  CUSTOMIZER="$SITE/wp-admin/admin-ajax.php?action=yootheme&yootheme=customizer"
  FIELDS=('#user_login' '#user_pass' '#wp-submit')
fi

cd "$PB"

pw() { timeout 60 "$PW" -s="$1" "${@:2}" >/dev/null 2>&1 || true; }
js() { timeout 60 "$PW" -s="$1" eval "$2" 2>/dev/null | sed -n 2p | jq -r 'if type == "string" then . else tojson end' 2>/dev/null || true; }
login() { # <session> <user> <password>
  pw "$1" open "$LOGIN"
  pw "$1" fill "${FIELDS[0]}" "$2"; pw "$1" fill "${FIELDS[1]}" "$3"; pw "$1" click "${FIELDS[2]}"
  sleep 3
  pw "$1" goto "$CUSTOMIZER"
  for _ in $(seq 1 20); do [[ "$(js "$1" 'String(typeof window.yootheme?.http)')" == function ]] && return; sleep 1; done
  echo "FAIL $2 cannot open the customizer"; exit 1
}
# Joomla names a setting after its template style.
key() { if [[ "$PLATFORM" == joomla ]]; then echo "$STYLE:$1"; else echo "$1"; fi; }
# Layout Sync's own routes, as the panel calls them: prints the JSON answer or "ERR <status>".
route() { js "$1" "yootheme.http('layout-sync/$2').post($3).json(r => JSON.stringify(r)).catch(e => 'ERR ' + e.status)"; }
config() { # the stored theme settings as JSON
  if [[ "$PLATFORM" == joomla ]]; then sql "SELECT JSON_UNQUOTE(JSON_EXTRACT(params, '\$.config')) FROM joom_template_styles WHERE id = $STYLE" --raw; else wp eval 'echo get_theme_mod("config"), "\n";'; fi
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
  if [[ "$PLATFORM" == joomla ]]; then fixture delete >/dev/null || true; docker exec "$LAB-joomla-1" rm -f /tmp/lse2e-rights.php; else wp user delete lse2e-client --yes >/dev/null || true; fi
  "$PW" -s="$A" close >/dev/null 2>&1 || true
  "$PW" -s="$C" close >/dev/null 2>&1 || true
}
START="$(stored webp)"
if [[ "$START" == null ]]; then trap 'cleanup "delete c.webp;"' EXIT; else trap 'cleanup "c.webp = $START;"' EXIT; fi

if [[ "$PLATFORM" == joomla ]]; then
  docker cp "$HERE/joomla-rights-fixture.php" "$LAB-joomla-1:/tmp/lse2e-rights.php"
  ART="$(fixture create "$CLIENT_PASS" | awk '/^article/ {print $2}')"
  [[ -n "$ART" ]] || { echo "FAIL fixture: $(fixture create "$CLIENT_PASS")"; exit 1; }
else
  wp user create lse2e-client lse2e-client@example.test --role=editor --user_pass="$CLIENT_PASS" >/dev/null
  wp user add-cap lse2e-client edit_theme_options >/dev/null
fi
login "$A" admin "$PASS"
login "$C" lse2e-client "$CLIENT_PASS"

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
