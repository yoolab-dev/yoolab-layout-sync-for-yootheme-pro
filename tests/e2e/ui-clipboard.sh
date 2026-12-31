#!/usr/bin/env bash
# shellcheck disable=SC2016  # JS/PHP code in single quotes is intentional
# Cross-site clipboard in the real builders: copy on WordPress, paste on WordPress and on Joomla,
# in one browser (its clipboard carries the data between the sites). Argument or TARGET: joomla (default), joomla54 or
# joomla-php85; all can run at once, each has a clipboard and a WordPress page of its own.
# Nothing is saved: builder changes stay unsaved and are discarded on navigation.
# Fixtures: WP page `lse2e-clip-<target>`, Joomla article `lse2e-page`; both removed at the end.
set -euo pipefail

export TARGET="${1:-${TARGET:-joomla}}" # the site pasted on; copied on the lab's WordPress, for joomla-php85 on the one with the newest PHP
# shellcheck source=tests/e2e/suite.sh
source "$(dirname "${BASH_SOURCE[0]}")/suite.sh"
S="lse2e-clip-$TARGET-$BROWSER"
ENVS=(-e "LS_PAGE=lse2e-clip-$TARGET") # for every wp
WP="${base[$WORDPRESS]}"
JM="$SITE"
IMG=wp-content/themes/yootheme/assets/images/element-image-placeholder.png

pw() { step "$S" "$@"; }
js() { eval_in "$S" "$1"; }
enc() { jq -rn --arg u "$1" '$u|@uri'; }

# Builder state (internal Vue structure, read-only) and captured notifications/warnings.
BUILDER='(() => { let e = document.querySelector(".yo-builder-element"); while (e && !e.__vue__?._setupProxy?.Builder) e = e.parentElement; return e.__vue__._setupProxy.Builder; })()'
CAPTURE='const u = window.yootheme.uikit, o = u.notify; window.__ls = []; u.notify = (m, s) => (window.__ls.push(s + ": " + m), o(m, s)); const w = console.warn; console.warn = (...a) => (window.__ls.push("console: " + a.join(" ")), w(...a));'
notes() { js '() => JSON.stringify(window.__ls)'; }
clip() {  # read the OS clipboard by pasting into a temporary textarea
  code "$S" "
    await page.evaluate(() => { const t = document.createElement('textarea'); t.id = 'ls-probe'; t.style = 'position:fixed;top:0;left:0;z-index:99999'; document.body.append(t); t.focus(); });
    await page.keyboard.press('Control+v');
    await page.waitForFunction(() => document.getElementById('ls-probe').value, null, {timeout: 5000}).catch(() => {});
    return await page.evaluate(() => { const t = document.getElementById('ls-probe'); t.remove(); return t.value; });" | jq -r .
}
put() {   # write text to the OS clipboard (select + Ctrl+C in a textarea)
  # The copy event also comes when the textarea has lost the focus, and then the clipboard keeps what it had.
  local kept
  kept="$(code "$S" "
    await page.evaluate(text => {
      const t = document.createElement('textarea'); t.id = 'ls-probe'; t.value = text; document.body.append(t); t.select();
      window.copied = ''; document.addEventListener('copy', () => { window.copied = document.activeElement === t ? 'yes' : 'no'; }, {once: true});
    }, $1);
    await page.keyboard.press('Control+c');
    await page.waitForFunction(() => window.copied, null, {timeout: 5000});
    return await page.evaluate(() => (document.getElementById('ls-probe').remove(), window.copied));" | jq -r . 2>/dev/null)" || true
  [[ "$kept" == yes ]] || { echo "FAIL the copy did not reach the clipboard (textarea in focus: ${kept:-no answer})"; fail=1; }
}
press_on() { # <selector> <keys> [expression that becomes true then]: hovers, then presses
  code "$S" "
    await page.hover($(quote "$1"), {timeout: 15000}); await page.keyboard.press('$2');
    await page.waitForFunction($(quote "${3:-true}"), null, {timeout: 5000, polling: 50});" >/dev/null || echo "  ! $2 on $1: never true: ${3-}"
}
note() { echo "window.__ls.some(m => m.includes('$1'))"; }
# No dialog is left, closing ones included. Until then UIkit keeps the focus inside it, and a copy made elsewhere copies nothing.
CLOSED='!document.documentElement.classList.contains("uk-modal-page")'
open_builder() {  # <customizer URL> <section of the page>: opens Pages > Builder for the previewed page
  pw goto "$1"
  code "$S" "
    await page.waitForFunction(() => window.yootheme?.uikit?.notify, null, {timeout: 30000});
    await page.getByRole('link', {name: 'Pages', exact: true}).first().click({timeout: 30000});
    await page.getByRole('button', {name: 'Builder', exact: true}).first().click({timeout: 30000});
    await page.waitForSelector($(quote "h3:text-is(\"$2\")"), {timeout: 30000}); await page.waitForSelector('.yo-builder-element');
    await page.evaluate(() => { $CAPTURE });" >/dev/null || echo "  ! the builder did not open: $1"
}

# shellcheck disable=SC2329  # invoked by the EXIT trap
cleanup() {
  browser_close "$S"
  wp eval 'foreach (get_posts(["post_type" => "page", "name" => getenv("LS_PAGE"), "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);' >/dev/null || true
  compose exec -T "$TARGET" sh -c 'php /tmp/lse2e-fixture.php delete; rm -f /tmp/lse2e-fixture.php' >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "== fixtures"
LAYOUT='{"type":"layout","children":[{"type":"section","name":"Clip Alpha","props":{"style":"default"},"children":[{"type":"row","children":[{"type":"column","props":{"width_medium":"1-1"},"children":[{"type":"headline","props":{"content":"Clip Alpha headline","title_element":"h2"}},{"type":"image","props":{"image":"'"$IMG"'"}}]}]}]},{"type":"section","name":"Clip Beta","props":{"style":"muted"},"children":[{"type":"row","children":[{"type":"column","props":{"width_medium":"1-1"},"children":[{"type":"text","props":{"content":"<p>Clip Beta text</p>"}}]}]}]}]}'
ENVS+=(-e "LS_LAYOUT=$LAYOUT")
WID=$(wp eval 'foreach (get_posts(["post_type" => "page", "name" => getenv("LS_PAGE"), "post_status" => "any"]) as $p) wp_delete_post($p->ID, true);
  echo wp_insert_post(["post_type" => "page", "post_status" => "publish", "post_name" => getenv("LS_PAGE"), "post_title" => "LS E2E Clip", "post_content" => "<!-- " . getenv("LS_LAYOUT") . " -->"]), "\n";' | tail -1)
put_file joomla-fixture.php /tmp/lse2e-fixture.php
JID=$(php_file /tmp/lse2e-fixture.php | awk '{print $2}')

echo "== login (one browser, both sites)"
browser_open "$S"
sign_in "$S" admin "$PASS"
# WordPress keeps all sessions of a user in one row: two sign-ins at the same moment overwrite each other, and one
# browser is signed out again. The run for the other site signs in as the same user.
exec {lock}>"$root/.playwright/$WORDPRESS-sign-in.lock"
flock "$lock"
sign_in_at "$S" "$WP/wp-login.php" '#user_login' admin '#user_pass' "$PASS" '#wp-submit'
exec {lock}>&-

echo "== P1 copy a section on WordPress (and the one-time hint)"
open_builder "$WP/wp-admin/admin-ajax.php?action=yootheme&yootheme=customizer&site=$(enc "$WP/?page_id=$WID")" "Clip Alpha"
js '() => (localStorage.removeItem("layoutSync.clipboardHint"), 1)' >/dev/null
press_on 'h3:text-is("Clip Alpha")' Control+c "$(note 'Copied: Clip Alpha')"
c=$(clip)
check "P1 envelope" "$c" '"format":"layout-sync/clipboard"'
check "P1 version stamp" "$c" "\"yootheme\":\"$(wp theme get yootheme --field=version)\""
check "P1 media made absolute" "$c" "\"image\":\"$WP/$IMG\""
check "P1 notification" "$(notes)" 'success: Copied: Clip Alpha'
check "P10 hint shown once" "$(notes)" 'Tip: hover any section'

echo "== P2 paste after another section (same page)"
press_on 'h3:text-is("Clip Beta")' Control+v "$(note 'Pasted: Clip Alpha')"
check "P2 order" "$(js "() => JSON.stringify($BUILDER.node.children.map(s => s.name))")" '["Clip Alpha","Clip Beta","Clip Alpha"]'
check "P2 media relative again" "$(js "() => JSON.stringify($BUILDER.node.children[2])")" "\"image\":\"$IMG\""
check "P2 builder modified" "$(js "() => $BUILDER.modified")" 'true'

echo "== P3 copy an image element"
press_on '.yo-builder-element >> nth=1' Control+c "$(note 'Copied: Image')"
check "P3 image element" "$(clip)" '"node":{"type":"image"'

echo "== P4 paste on Joomla (other site) after an element"
open_builder "$JM/administrator/index.php?option=com_ajax&p=customizer&templateStyle=$STYLE&format=html&site=$(enc "$JM/index.php?option=com_content&view=article&id=$JID&catid=2")" "E2E Section"
press_on '.yo-builder-element >> nth=0' Control+v "$(note 'Pasted: Image')"
COL="$BUILDER.node.children[0].children[0].children[0].children"
check "P4 inserted after text" "$(js "() => JSON.stringify($COL.map(c => c.type))")" '["text","image"]'
check "P4 media points at source" "$(js "() => JSON.stringify(${COL}[1].props)")" "\"image\":\"$WP/wp-content/"
check "P4 notification" "$(notes)" "Pasted: Image from ${WP#*://}"
lacks "P10 hint not repeated on the same site" "$(js '() => String(localStorage.getItem("layoutSync.clipboardHint"))')" 'null'

echo "== P5 guard: element onto a section"
press_on 'h3:text-is("E2E Section")' Control+v "$(note 'cannot go inside')"
check "P5 unchanged" "$(js "() => $COL.length")" '2'
check "P5 warning" "$(notes)" 'warning: Image cannot go inside E2E Section'

echo "== P6 unknown element type"
put "JSON.stringify({format: 'layout-sync/clipboard', v: 1, yootheme: '5.0.56', source: 'http://example.test/', node: {type: 'no_such_element', props: {}}})"
press_on '.yo-builder-element >> nth=0' Control+v "$(note 'Cannot paste')"
check "P6 unchanged" "$(js "() => $COL.length")" '2'
check "P6 refused" "$(notes)" 'no no_such_element element'

echo "== P7 copied from a newer YOOtheme: UIkit confirm, cancelled"
put "JSON.stringify({format: 'layout-sync/clipboard', v: 1, yootheme: '9.9.0', source: 'http://example.test/', node: {type: 'headline', props: {content: 'From the future'}}})"
press_on '.yo-builder-element >> nth=0' Control+v "document.querySelector('.uk-modal.uk-open')"
check "P7 asks" "$(js '() => document.querySelector(".uk-modal.uk-open")?.innerText ?? ""')" 'Copied from YOOtheme 9.9.0'
after "$S" 'document.querySelector(".uk-modal.uk-open .uk-modal-close")?.click()' "$(note 'Paste cancelled') && $CLOSED" >/dev/null
check "P7 unchanged" "$(js "() => $COL.length")" '2'

echo "== P9 malformed and hostile payloads are ignored"
put "'{\"format\":\"layout-sync/clipboard\",\"v\":1,\"node\":{\"type\":\"<img src=x onerror=alert(1)>\"}}'"
press_on '.yo-builder-element >> nth=0' Control+v # answered before the next paste is
put "'{\"format\":\"layout-sync/clipboard\",\"v\":1,\"node\":{\"type\":\"headline\",\"__proto__\":{\"polluted\":1},\"props\":{\"content\":\"P9\"}}}'"
press_on '.yo-builder-element >> nth=0' Control+v "$(note 'Pasted: Headline')"
check "P9 bad type not inserted" "$(js "() => JSON.stringify($COL.map(c => c.type))")" '["text","headline","image"]'
check "P9 no prototype pollution" "$(js '() => String(({}).polluted)')" 'undefined'

echo "== P8 Clipboard tab in the add-element modal"
put "JSON.stringify({format: 'layout-sync/clipboard', v: 1, yootheme: '5.0.56', source: 'http://example.test/', node: {type: 'headline', name: 'From the tab', props: {content: 'Tab paste'}}})"
after "$S" '[...document.querySelectorAll("a")].find(a => a.getAttribute("aria-label") === "Add Element" || a.title === "Add Element" || a.textContent.trim() === "Add Element").click()' \
  '[...document.querySelectorAll(".uk-modal.uk-open a")].some(a => a.textContent.trim() === "clipboard")' >/dev/null
after "$S" '[...document.querySelectorAll(".uk-modal.uk-open a")].find(a => a.textContent.trim() === "clipboard").click()' 'document.querySelector("[data-layout-sync-paste]")' >/dev/null
code "$S" "await page.focus('[data-layout-sync-paste]'); await page.keyboard.press('Control+v');" >/dev/null || true
check "P8 tab shows the copy" "$(after "$S" 1 'document.querySelector("[data-layout-sync-insert]")' '() => document.querySelector(".uk-modal.uk-open")?.innerText ?? ""')" 'From the tab'
after "$S" 'document.querySelector("[data-layout-sync-insert]").click()' "$(note 'Pasted: From the tab')" >/dev/null
check "P8 inserted by the modal" "$(js "() => JSON.stringify($COL.map(c => c.name || c.type))")" '"From the tab"'

echo "== P11 builder internals missing: the clipboard turns itself off, silently"
js '() => { for (const el of document.querySelectorAll("[class*=yo-builder], [class*=yo-builder] *")) Object.defineProperty(el, "__vue__", { value: undefined, configurable: true }); return 1 }' >/dev/null
BEFORE=$(js "() => $COL.length")
press_on '.yo-builder-element >> nth=0' Control+c "$(note 'clipboard turned off')"
sleep 1 # the time for a notification that must not come
check "P11 warning in the console" "$(notes)" 'console: [layout-sync] clipboard turned off'
lacks "P11 no copy notification" "$(notes | grep -o 'Copied: [^"]*' | tail -1)" 'Copied: Text'
check "P11 builder untouched" "$(js "() => $COL.length")" "$BEFORE"

exit "$fail"
