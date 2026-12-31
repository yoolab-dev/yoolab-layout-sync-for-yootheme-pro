#!/usr/bin/env bash
# shellcheck disable=SC2016  # PHP code in single quotes is intentional
# Browser e2e of the conflict guard in the real YOOtheme customizer, two users.
# TARGET=wordpress (default), joomla or joomla54.
# admin and a temporary administrator `editor2` each add a disabled custom script titled "LS …";
# the stale tab must get the 409. Cleanup removes only those "LS …" scripts and editor2.
set -euo pipefail

# shellcheck source=tests/e2e/suite.sh
source "$(dirname "${BASH_SOURCE[0]}")/suite.sh"
PASS_B="lse2e-editor2-$RANDOM$RANDOM"
A="lse2e-a-$TARGET-$BROWSER"
B="lse2e-b-$TARGET-$BROWSER"

scripts() {
  if [[ "$PLATFORM" == joomla ]]; then
    db "SELECT JSON_EXTRACT(JSON_UNQUOTE(JSON_EXTRACT(params, '\$.config')), '\$.scripts[*].service_title', '\$.scripts[*].type') FROM #__template_styles WHERE id = $STYLE"
  else
    wp eval '$c = json_decode((string) get_theme_mod("config"), true); echo implode(" | ", array_map(fn($s) => $s["service_title"] ?? $s["type"], $c["scripts"] ?? [])), "\n";'
  fi
}

add_script() { # <session> <title>: Settings > Scripts > Add Script > Custom Script, disabled, Save
  code "$1" "
    const click = (role, name) => page.getByRole(role, {name, exact: true}).first().click({timeout: 15000});
    await click('link', 'Settings'); await click('link', 'Scripts'); await click('button', 'Add Script'); await click('link', 'Custom Script');
    await page.getByRole('checkbox', {name: 'Disable script'}).first().check({timeout: 15000});" >/dev/null || echo "  ! $1: no new script"
  edit_title_and_save "$1" "$2"
}

edit_title_and_save() { # <session> <title>, on the script editor. LAST_NOTICE: the server's answer, and what YOOtheme shows when it refused
  LAST_NOTICE="$(code "$1" "
    await page.getByRole('textbox', {name: 'Title'}).first().fill($(quote "$2"), {timeout: 15000});
    const [answer] = await Promise.all([
      page.waitForResponse(r => r.request().method() === 'POST' && r.url().includes('customizer') && !r.url().includes('layout-sync'), {timeout: 15000}),
      page.getByRole('button', {name: 'Save', exact: true}).first().click({timeout: 15000})]);
    if (answer.ok()) return 'server: 200';
    await page.waitForSelector('.uk-notification-message', {timeout: 5000});
    return await page.evaluate(status => { const all = [...document.querySelectorAll('.uk-notification-message')]; const text = all.map(e => e.innerText.trim()).join(' || '); all.forEach(e => e.remove()); return 'server: ' + status + ' ' + text; }, answer.status());" | jq -r . 2>/dev/null)" || true
  echo "  $1 save: ${LAST_NOTICE:-no answer}"
}

user_delete() {
  if [[ "$PLATFORM" == joomla ]]; then
    [[ -z "$(db "SELECT id FROM #__users WHERE username = 'editor2'")" ]] || joomla user:delete --username=editor2 -n >/dev/null
  else
    ! wp user get editor2 --field=ID >/dev/null 2>&1 || wp user delete editor2 --yes >/dev/null
  fi
}
user_delete
if [[ "$PLATFORM" == joomla ]]; then
  joomla user:add --username=editor2 --name=editor2 --password="$PASS_B" --email=editor2@example.test --usergroup="Super Users" -n >/dev/null
else
  wp user create editor2 editor2@example.test --role=administrator --user_pass="$PASS_B" >/dev/null
fi

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  if [[ "$PLATFORM" == joomla ]]; then
    put_file joomla-scripts.php /tmp/lse2e-scripts.php \
      && compose exec -T "$TARGET" sh -c 'php /tmp/lse2e-scripts.php; rm -f /tmp/lse2e-scripts.php' >/dev/null || true
  else
    wp eval '$c = json_decode((string) get_theme_mod("config"), true);
      $before = count($c["scripts"] ?? []);
      $c["scripts"] = array_values(array_filter($c["scripts"] ?? [], fn($s) => !str_starts_with((string) ($s["service_title"] ?? ""), "LS ")));
      if (count($c["scripts"]) !== $before) set_theme_mod("config", json_encode($c, JSON_UNESCAPED_SLASHES));' || true
  fi
  user_delete || true
  browser_close "$A"; browser_close "$B"
}
trap cleanup EXIT

echo "== U1 both users open the customizer"
{ browser_open "$A"; sign_in "$A" admin "$PASS"; open_customizer "$A"; } & first=$!
browser_open "$B"; sign_in "$B" editor2 "$PASS_B"; open_customizer "$B"
wait "$first"

echo "== U2 editor2 saves"
add_script "$B" "LS editor2 script"
check "U2 saved" "$LAST_NOTICE" "server: 200"
check "U2 stored" "$(scripts)" "LS editor2 script"

echo "== U3 editor2 saves again from the same tab"
edit_title_and_save "$B" "LS editor2 script v2"
check "U3 saved" "$LAST_NOTICE" "server: 200"

echo "== U4 admin saves from the stale tab"
add_script "$A" "LS admin stale"
check "U4 refused (409)" "$LAST_NOTICE" "saved the theme settings at"
check "U4 names editor2" "$LAST_NOTICE" "editor2"
lacks "U4 not stored" "$(scripts)" "LS admin stale"

echo "== U5 a second admin tab does not unlock the stale one"
code "$A" "const second = await page.context().newPage(); await second.goto($(quote "$CUSTOMIZER")); await second.waitForFunction(() => window.yootheme?.http); await second.close();" >/dev/null
edit_title_and_save "$A" "LS admin stale retry"
check "U5 still refused" "$LAST_NOTICE" "saved the theme settings at"

echo "== U6 admin reloads and saves"
open_customizer "$A"
add_script "$A" "LS admin fresh"
check "U6 saved" "$LAST_NOTICE" "server: 200"
S6="$(scripts)"
check "U6 admin script stored" "$S6" "LS admin fresh"
check "U6 editor2 script kept" "$S6" "LS editor2 script v2"

echo "== U7 history recorded who changed the scripts group"
if [[ "$PLATFORM" == joomla ]]; then
  check "U7 events" "$(joomla layoutsync:list --item="$STYLE:scripts" --limit=3 --format=csv | cut -d, -f7 | tr '\n' ' ')" "Admin editor2"
else
  check "U7 events" "$(wp layoutsync list --item=scripts --limit=3 --format=csv | cut -d, -f7 | tr '\n' ' ')" "admin editor2"
fi

exit "$fail"
