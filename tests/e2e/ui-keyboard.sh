#!/usr/bin/env bash
# shellcheck disable=SC2016  # JS in single quotes is intentional
# The History panel and its restore dialog for someone who works with the keyboard or a screen reader, in the real
# customizer. The plugin shows nothing to visitors, so this is all there is to look at.
#   - axe-core (it comes with `npm ci`) looks at what the plugin puts on the page and at nothing else: the page around
#     it is YOOtheme's builder. The colours are YOOtheme's too, the plugin sets none: what axe says about them is told
#     in a note and not judged.
#   - The keyboard: Enter opens the dialog with the focus inside, Tab and Shift+Tab go round inside, a long list of
#     changes scrolls, Escape closes the dialog unless a restore runs, and the focus is back on the button that opened it.
#   - UIkit's own dialog behind "Name" is only told (note): it is not the plugin's to repair.
# Touches only its own library item `lse2e-keys`, removed at the end.
set -euo pipefail

# shellcheck source=tests/e2e/suite.sh
source "$(dirname "${BASH_SOURCE[0]}")/suite.sh"
S="lse2e-keys-$TARGET-$BROWSER"
ITEM=lse2e-keys
AXE="$root/node_modules/axe-core/axe.min.js"
[[ -f "$AXE" ]] || { echo "FAIL $AXE is missing, run: npm ci"; exit 1; }

js() { eval_in "$S" "$1"; }
# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  js "yootheme.http('builder/library').query({id: '$ITEM'}).delete().res(r => String(r.status)).catch(e => 'ERR ' + e.status)" >/dev/null || true
  browser_close "$S"
}
trap cleanup EXIT

# axe-core on one element of the page. $found: "axe: nothing", or its findings; $faint: how many are about colours.
audit() { # <element>
  local answer
  answer="$(code "$S" "
    if (!(await page.evaluate(() => !!window.axe))) await page.addScriptTag({path: $(quote "$AXE")});
    return await page.evaluate(async () => {
      const found = await window.axe.run($1, {resultTypes: ['violations']});
      const all = found.violations.flatMap(v => v.nodes.map(n => ({rule: v.id, text: v.id + ' (' + v.impact + '): ' + n.html.replace(/\s+/g, ' ').slice(0, 120)})));
      return {rules: found.passes.length + found.violations.length, faint: all.filter(f => f.rule === 'color-contrast').length, found: all.filter(f => f.rule !== 'color-contrast').map(f => f.text)};
    });")" || true
  rules="$(jq -r '.rules // 0' <<<"$answer" 2>/dev/null || echo 0)"
  faint="$(jq -r '.faint // 0' <<<"$answer" 2>/dev/null || echo 0)"
  found="$(jq -r 'if (.found | length) == 0 then "axe: nothing" else .found | join("; ") end' <<<"$answer" 2>/dev/null || echo "no answer")"
}
field() { jq -r "$1 | if type == \"array\" then join(\", \") else tostring end" <<<"$WALK" 2>/dev/null || echo "no answer"; }

# What the keyboard walks share. The names it gives to where the focus is are the ones the checks below ask for.
KEYS="
  const where = () => page.evaluate(() => {
    const a = document.activeElement, d = document.querySelector('[data-layout-sync-modal]');
    if (!a || a === document.body) return 'the page';
    if (a.dataset.opener) return 'the button that opened it';
    if (!d || !d.contains(a)) return 'outside, on ' + a.localName;
    return a === d ? 'the dialog' : a.matches('[data-layout-sync-preview]') ? 'the list' : a.matches('[data-layout-sync-confirm]') ? 'Confirm' : a.matches('.uk-modal-close') ? 'Cancel' : a.localName;
  });
  const key = async name => { await page.keyboard.press(name); await page.waitForTimeout(80); }; // Firefox moves the focus a moment after the key
  const isOpen = () => page.evaluate(() => !!document.querySelector('[data-layout-sync-modal].uk-open'));
  const gone = () => page.waitForFunction(() => !document.querySelector('[data-layout-sync-modal]'), null, {timeout: 3000}).then(() => true, () => false);
  const open = async () => {
    // A dialog that a failed step left open: closed the way no keyboard is needed for.
    if (await page.evaluate(() => { const d = document.querySelector('[data-layout-sync-modal]'); if (d) window.UIkit.modal(d).hide(); return !!d; })) await gone();
    await page.evaluate(() => document.querySelector('[data-opener]').focus());
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.querySelector('[data-layout-sync-modal].uk-open [data-layout-sync-confirm]')?.disabled === false, null, {timeout: 15000});
    // UIkit puts the focus into the dialog when it has finished showing it.
    await page.waitForFunction(() => document.querySelector('[data-layout-sync-modal]').contains(document.activeElement), null, {timeout: 3000}).catch(() => {});
  };
  const closed = async () => (await gone() ? 'closed' : 'still open') + ', focus on ' + await where();
  const reach = async stop => { for (let i = 0; i < 4 && await where() !== stop; i++) await key('Tab'); return await where() === stop; };"

echo "== login and fixture ($PLATFORM)"
browser_open "$S"
sign_in "$S" admin "$PASS"
open_customizer "$S"
# A runner that quietly falls back to Chrome would record a test that never ran.
check "the browser is $BROWSER" "$(js '() => /Firefox\//.test(navigator.userAgent) ? "firefox" : /Chrome\//.test(navigator.userAgent) ? "chrome" : "webkit"')" "$BROWSER"
# A library item whose two versions differ in thirty values: the preview of a restore is longer than its box.
js "(async () => {
  const library = () => yootheme.http('builder/library');
  for (const v of ['a', 'b']) await library().post({id: '$ITEM', element: {name: 'E2E Keys', type: 'layout', props: Object.fromEntries([...Array(30).keys()].map(n => ['value_' + n, v + n])), children: []}}).res(); })()" >/dev/null
FIRST=$(history "$ITEM" | awk -F, '$6 == "added" { print $1; exit }' || true)
check "fixture recorded" "$(history "$ITEM" | cut -d, -f6 | tr '\n' ' ')" "changed added"

echo "== A1 the panel, as axe-core sees it"
open_panel
after "$S" "$(choose_kind library)" "$LISTED" >/dev/null
after "$S" 'document.querySelector("[data-settings-toggle]").click()' 'document.querySelector("[data-setting=keep]")' >/dev/null
audit 'document.querySelector("[data-settings-toggle]").parentElement'
check "A1 axe-core ran on the panel" "$([[ "$rules" -gt 5 ]] && echo yes || echo "$rules rules")" "yes"
check "A1 the panel with its settings" "$found" "axe: nothing"
faint_panel="$faint"

echo "== A2 the restore dialog, as axe-core sees it"
code "$S" "$KEYS
  await page.evaluate(id => { [...document.querySelectorAll('[data-event]')].find(r => r.dataset.event === id).querySelector('[data-restore]').dataset.opener = '1'; }, $(quote "$FIRST"));
  await open();" >/dev/null || echo "  ! the dialog did not open"
audit 'document.querySelector("[data-layout-sync-modal]")'
check "A2 axe-core ran on the dialog" "$([[ "$rules" -gt 5 ]] && echo yes || echo "$rules rules")" "yes"
check "A2 the dialog with a long preview" "$found" "axe: nothing"
[[ "$faint_panel$faint" == 00 ]] || echo "note $TARGET: axe-core finds $faint_panel texts of the panel and $faint of the dialog too faint: those are the colours of YOOtheme's customizer, the plugin sets none"

echo "== K1 the dialog with the keyboard"
WALK="$(code "$S" "$KEYS
  const out = {};
  await open();
  out.opened = await where();
  out.name = await page.evaluate(() => { const box = document.querySelector('[data-layout-sync-modal] [role=dialog]'); return document.getElementById(box?.getAttribute('aria-labelledby') ?? '')?.textContent ?? 'no name'; });
  out.tab = []; for (let i = 0; i < 4; i++) { await key('Tab'); out.tab.push(await where()); }
  out.back = []; for (let i = 0; i < 4; i++) { await key('Shift+Tab'); out.back.push(await where()); }
  out.onList = await reach('the list');
  for (const name of ['ArrowDown', 'ArrowDown', 'End']) await key(name);
  await page.waitForTimeout(300); // WebKit scrolls over a few frames
  out.list = await page.evaluate(() => { const l = document.querySelector('[data-layout-sync-preview]'); return (l.scrollHeight > l.clientHeight ? 'longer than its box' : 'fits its box') + ', ' + (l.scrollTop > 0 ? 'scrolled' : 'at its top'); });
  await key('Escape');
  out.escape = await closed();
  await open();
  await key('Shift+Tab'); await key('Shift+Tab');
  await key('Escape');
  out.escapeAfterBack = await closed();
  await open();
  await reach('Cancel');
  await key('Enter');
  out.cancel = await closed();
  return out;")" || true
check "K1 Enter opens it with the focus inside" "$(field .opened)" "the dialog"
check "K1 it is announced by its title" "$(field .name)" "Restore: Library: E2E Keys"
check "K1 Tab goes round inside" "$(field .tab)" "the list, Cancel, Confirm, the list"
check "K1 Shift+Tab goes round inside" "$(field .back)" "Confirm, Cancel, the list, Confirm"
check "K1 the long list scrolls with the keyboard" "$(field .list)" "longer than its box, scrolled"
check "K1 Escape closes it, the focus is back" "$(field .escape)" "closed, focus on the button that opened it"
check "K1 after Shift+Tab, Escape still closes it" "$(field .escapeAfterBack)" "closed, focus on the button that opened it"
check "K1 Cancel with Enter closes it, the focus is back" "$(field .cancel)" "closed, focus on the button that opened it"

echo "== K2 a restore with the keyboard: one that fails, then one that takes its time"
WALK="$(code "$S" "$KEYS
  const out = {};
  let asked = 0;
  const restore = url => decodeURIComponent(url.href).includes('layout-sync/restore');
  await page.route(restore, async route => {
    if (++asked === 1) return route.fulfill({status: 500, contentType: 'text/plain', body: 'The line was cut'});
    await page.waitForTimeout(1500); // the code that playwright-cli runs has no setTimeout
    await route.continue();
  });
  try {
    await open();
    if (!await reach('Confirm')) await page.evaluate(() => document.querySelector('[data-layout-sync-confirm]').focus());
    await key('Enter');
    await page.waitForFunction(() => document.querySelector('[data-layout-sync-failed]'), null, {timeout: 10000});
    out.failed = await page.evaluate(() => document.querySelector('[data-layout-sync-failed]').textContent) + ', focus on ' + await where();
    if (await where() !== 'Confirm') await page.evaluate(() => document.querySelector('[data-layout-sync-confirm]').focus());
    await key('Enter');
    await page.waitForFunction(() => document.querySelector('[data-layout-sync-confirm]').disabled, null, {timeout: 5000});
    out.running = [await where()];
    await key('Shift+Tab'); out.running.push(await where());
    await key('Tab'); out.running.push(await where());
    await key('Escape');
    await page.waitForTimeout(300);
    out.escapeWhileRunning = (await isOpen()) ? 'still open' : 'closed';
    await page.waitForFunction(() => document.querySelector('[data-layout-sync-restored]') && !document.querySelector('[data-layout-sync-modal]'), null, {timeout: 15000});
    out.restored = await page.evaluate(() => document.querySelector('[data-layout-sync-restored]').innerText.split('.')[0]) + ', focus on ' + await where();
  } finally { await page.unroute(restore); }
  // UIkit's own dialog, the prompt behind Name: told only.
  try {
    await page.evaluate(() => { const b = document.querySelector('[data-opener]').closest('[data-event]').querySelector('[data-name-version]'); b.dataset.named = '1'; b.focus(); });
    await page.keyboard.press('Enter');
    await page.waitForFunction(() => document.activeElement?.matches('.uk-modal.uk-open input'), null, {timeout: 5000});
    await key('Shift+Tab'); await key('Shift+Tab');
    const left = await page.evaluate(() => !document.querySelector('.uk-modal.uk-open').contains(document.activeElement));
    await page.evaluate(() => document.querySelector('.uk-modal.uk-open input').focus());
    await key('Escape');
    await page.waitForFunction(() => !document.querySelector('.uk-modal.uk-open'), null, {timeout: 3000});
    await page.waitForTimeout(200);
    out.prompt = (left ? 'Shift+Tab leaves it' : 'Shift+Tab stays inside') + '; closed, the focus is on ' + (await page.evaluate(() => document.activeElement?.dataset?.named === '1') ? 'the button that opened it' : 'the page');
  } catch (e) { out.prompt = 'not looked at: ' + String(e).slice(0, 80); }
  return out;")" || true
check "K2 a failed restore says so, the focus is on the button to try again" "$(field .failed)" "The line was cut, focus on Confirm"
check "K2 while a restore runs, the focus stays inside: on the dialog, and Tab reaches only the list" "$(field .running)" "the dialog, the list, the list"
check "K2 Escape does not close it while the restore runs" "$(field .escapeWhileRunning)" "still open"
check "K2 after the restore it is closed, the focus is back" "$(field .restored)" 'Restored "Library: E2E Keys", focus on the button that opened it'
[[ "$(field .prompt)" == "Shift+Tab stays inside; closed, the focus is on the button that opened it" ]] || echo "note $TARGET: UIkit's own dialog behind \"Name\": $(field .prompt)"

exit "$fail"
