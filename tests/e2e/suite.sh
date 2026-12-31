# shellcheck shell=bash disable=SC2034,SC2016
# Shared by the suites run.sh starts: one site of the lab (TARGET: one of lib.sh's five), one browser.
# Browser steps go through `run-code`, the one command that playwright-cli and its Firefox/WebKit stand-in both have
# (PLAYWRIGHT_CLI: another program with the same commands).
# shellcheck source=tests/e2e/lib.sh
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
TARGET="${TARGET:-wordpress}"
PLATFORM="$([[ "$TARGET" == wordpress* ]] && echo wordpress || echo joomla)"
# The WordPress site `wp` talks to: the site under test, or the one a Joomla site's clipboard suite copies on (the one on the same kind of PHP).
WORDPRESS="$TARGET"
[[ "$PLATFORM" == wordpress ]] || WORDPRESS="$([[ "$TARGET" == joomla-php85 ]] && echo wordpress-php86 || echo wordpress)"
BROWSER="${BROWSER:-chrome}"
PASS=yootheme-local-123
HERE="$here"
SITE="${base[$TARGET]}"
CLI="${PLAYWRIGHT_CLI:-$HOME/.claude/node_modules/.bin/playwright-cli}"
ENVS=() # for wp: -e "NAME=value"
fail=0

wp() { compose exec -T "${ENVS[@]}" "wp-cli${WORDPRESS#wordpress}" wp --user=admin "$@" 2>/dev/null; }
joomla() { compose exec -T -u www-data "$TARGET" php cli/joomla.php "$@" 2>&1; }
db() { sql "$TARGET" "$1"; }
php_file() { compose exec -T "$TARGET" php "$@"; } # a script inside the container
put_file() { compose cp "$HERE/$1" "$TARGET:$2" >/dev/null 2>&1; }

check() { if [[ "$2" == *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: got [$2], want [$3]"; fail=1; fi; }
lacks() { if [[ "$2" != *"$3"* ]]; then echo "PASS $1"; else echo "FAIL $1: [$2] contains [$3]"; fail=1; fi; }

if [[ "$PLATFORM" == joomla ]]; then
  # YOOtheme's default template style: its id differs between Joomla versions.
  STYLE="$(db "SELECT id FROM #__template_styles WHERE template = 'yootheme' AND client_id = 0 ORDER BY home DESC, id LIMIT 1")"
  LOGIN="$SITE/administrator/index.php"
  CUSTOMIZER="$LOGIN?option=com_ajax&p=customizer&templateStyle=$STYLE&format=html"
  # A fresh Joomla starts a welcome tour on the first admin login, which leaves the customizer.
  db "UPDATE #__guidedtours SET autostart = 0 WHERE autostart = 1"
else
  LOGIN="$SITE/wp-login.php"
  CUSTOMIZER="$SITE/wp-admin/admin-ajax.php?action=yootheme&yootheme=customizer"
fi

# --- One browser session per name, headless.
mkdir -p "$root/.playwright" # a playwright-cli workspace of its own
quote() { jq -Rsr 'rtrimstr("\n") | @json' <<<"$1"; }
code() { # <session> <body of an async function with page>: prints the result as JSON
  (cd "$root" && timeout 90 "$CLI" -s="$1" --raw run-code "async page => { $2 }" 2>/dev/null)
}
# Chrome gives up every request that still waits for a connection (net::ERR_NETWORK_CHANGED) when a network address appears
# or disappears on this machine, and one does whenever any Docker container starts or stops. A suite that lost a request
# to the lab this way proves nothing, pass or fail: that run is void. Each session counts such requests from its start and
# says so when it is closed ("VOID …"); run.sh then repeats the suite. No other failure is repeated. Firefox and WebKit
# do not do this.
browser_open() {
  (cd "$root" && "$CLI" -s="$1" open about:blank >/dev/null 2>&1) || true
  [[ "$BROWSER" != chrome ]] || code "$1" "
    const context = page.context();
    context.layoutSyncDropped = [];
    context.on('requestfailed', request => {
      if (request.failure()?.errorText === 'net::ERR_NETWORK_CHANGED' && request.url().startsWith('http://localhost:')) context.layoutSyncDropped.push(request.url());
    });" >/dev/null || true
}
browser_close() {
  local dropped
  if [[ "$BROWSER" == chrome ]]; then
    dropped="$(code "$1" "return page.context().layoutSyncDropped ?? [];" | jq -r 'if length > 0 then "\(length) requests, the first \(.[0])" else empty end' 2>/dev/null || true)"
    [[ -z "$dropped" ]] || echo "VOID $1: Chrome dropped $dropped"
  fi
  (cd "$root" && "$CLI" -s="$1" close >/dev/null 2>&1) || true
}
step() { # <session> <goto|fill|click|check|press|hover> <address, selector or key> [text]
  local what
  what="$(quote "$3")"
  case "$2" in
    # An unsaved customizer asks before it lets go of the page.
    goto)
      code "$1" "await page.goto($what, {timeout: 60000});"
      (cd "$root" && "$CLI" -s="$1" dialog-accept >/dev/null 2>&1) # the stand-in accepts it by itself
      ;;
    fill) code "$1" "await page.fill($what, $(quote "${4-}"), {timeout: 15000});" ;;
    press) code "$1" "await page.keyboard.press($what);" ;;
    click | check | hover) code "$1" "await page.$2($what, {timeout: 15000});" ;;
    *) echo "suite: unknown step $2" >&2; exit 2 ;;
  esac >/dev/null || true
}
in_page() { quote "(() => { const it = ($1); return typeof it === 'function' ? it() : it; })()"; }
eval_in() { # <session> <expression or function>: the value, strings without quotes
  code "$1" "return await page.evaluate($(in_page "$2"));" | jq -r 'if type == "string" then . else tojson end' 2>/dev/null || true
}
after() { # <session> <what to do in the page> <expression that becomes true then> [what to read] [seconds]
  # One call for all of it: playwright-cli adds half a second to each. A condition that never comes true fails the check that reads the answer.
  local answer
  answer="$(code "$1" "
    await page.evaluate($(in_page "$2"));
    try { await page.waitForFunction($(quote "$3"), null, {timeout: ${5:-20}000, polling: 50}); } catch (e) { return 'never happened'; }
    return await page.evaluate($(in_page "${4:-1}"));" | jq -r 'if type == "string" then . else tojson end' 2>/dev/null)" || true
  [[ "$answer" != "never happened" ]] || echo "  ! $1: never true: $3" >&2
  echo "$answer"
}
sign_in() { # <session> <user> <password>, on a page without unsaved changes
  local user='#user_login' password='#user_pass' button='#wp-submit'
  [[ "$PLATFORM" == wordpress ]] || { user='#mod-login-username' password='#mod-login-password' button='#btn-login-submit'; }
  sign_in_at "$1" "$LOGIN" "$user" "$2" "$password" "$3" "$button"
}
sign_in_at() { # <session> <address> <user field> <user> <password field> <password> <button>
  # WordPress puts the focus into the user field 200 ms after its login page was read. A fill that is under way at that
  # moment types into that field, and the form, with an empty password, is not sent. So: fill until both fields hold their text.
  code "$1" "
    await page.goto($(quote "$2"), {timeout: 60000});
    for (let filled = false, tries = 0; !filled && tries < 5; tries++) {
      await page.fill($(quote "$3"), $(quote "$4")); await page.fill($(quote "$5"), $(quote "$6"));
      filled = await page.evaluate(([user, name, password, text]) => document.querySelector(user).value === name && document.querySelector(password).value === text, [$(quote "$3"), $(quote "$4"), $(quote "$5"), $(quote "$6")]);
    }
    await page.click($(quote "$7"));
    await page.waitForFunction(button => !document.querySelector(button) && document.readyState !== 'loading', $(quote "$7"));" >/dev/null || echo "  ! $1: $4 is not signed in"
}
open_customizer() { # <session>
  step "$1" goto "$CUSTOMIZER"
  [[ "$(after "$1" 1 'typeof window.yootheme?.http === "function" && document.readyState === "complete"' 'typeof window.yootheme.http' 30)" == function ]] || { echo "FAIL $1: the customizer did not open"; exit 1; }
}

# --- The History panel (Settings > History), for the suites that work in it. S is the suite's session.
# History as CSV (id,when,kind,item,name,action,author,label), newest first.
history() {
  if [[ "$PLATFORM" == joomla ]]; then joomla layoutsync:list --item="$1" --limit="${2:-10}" --format=csv; else wp layoutsync list --item="$1" --limit="${2:-10}" --format=csv; fi
}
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
