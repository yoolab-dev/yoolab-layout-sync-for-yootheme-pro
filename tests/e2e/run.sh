#!/usr/bin/env bash
# Every suite on Layout Sync's own lab (tests/e2e/lab: WordPress, Joomla 6 and Joomla 5.4 with YOOtheme Pro, and a
# WordPress and a Joomla 6 on the newest PHP). Start it once with tests/e2e/lab/setup.sh. Builds the plugin and installs
# it first. PHP must report nothing about the plugin meanwhile; on the two sites with the newest PHP that includes
# deprecations and notices. The ui-keyboard suite needs axe-core: npm ci.
#
# Usage: tests/e2e/run.sh [wordpress|joomla|joomla54|wordpress-php86|joomla-php85|all]
#   (default: all, at the same time; the output comes site by site)
#   BROWSER=firefox|webkit with PLAYWRIGHT_CLI=<a program that drives it>, see suite.sh. SUITES="ui-panel rights": only those.
#   The wp-cli suite needs no browser: it runs with Chrome only. faults.py and upgrade.sh run on their own.
#   A suite in which Chrome dropped requests (a container started or stopped on this machine) is void and runs again.
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
target="${1:-all}"

# shellcheck source=tests/e2e/lib.sh
source "$here/lib.sh"
[[ "$target" == all || -n "${base[$target]:-}" ]] || { echo "e2e: unknown target '$target'" >&2; exit 2; }
status=0
wanted() { [[ -z "${SUITES:-}" || " $SUITES " == *" $1 "* ]]; }
suite() { # <site> <suite>
    # A run in which Chrome dropped requests to the lab is void (suite.sh, browser_open): it is repeated, three times at
    # most, and its lines are shown marked, so that they are not read as results. No other failure is repeated.
    wanted "$2" || return 0
    local try out code
    out="$(mktemp)"
    for try in 1 2 3; do
        echo "##### $1: $2"
        code=0
        TARGET="$1" "$here/$2.sh" >"$out" 2>&1 || code=$?
        if ! grep -q '^VOID ' "$out"; then
            cat "$out"
            break
        fi
        sed 's/^/void| /' "$out"
        code=75
        echo "$1: $2 was void, $([[ $try == 3 ]] && echo "three times: too many containers start and stop on this machine" || echo "it runs again")"
    done
    rm -f "$out"
    [[ $code == 0 ]] || { status=1; echo "FAIL $1: $2"; }
}
install_plugin() { # <site>
    install_zip "$1" "$root/dist/$slug-$([[ $1 == wordpress* ]] && echo wordpress || echo joomla)-0.0.0-dev.zip"
    switch "$1" on
}

if [[ -n "${ONLY:-}" ]]; then # one suite on a site that has the plugin already: the clipboard stage below
    suite "$target" "$ONLY"
    exit "$status"
fi
if [[ "${BROWSER:-chrome}" != chrome && -z "${PLAYWRIGHT_CLI:-}" ]]; then
    echo "e2e: BROWSER=$BROWSER needs PLAYWRIGHT_CLI, or this would test Chrome again" >&2
    exit 2
fi
if wanted ui-keyboard && [[ ! -f "$root/node_modules/axe-core/axe.min.js" ]]; then
    echo "e2e: axe-core is missing, run: npm ci" >&2
    exit 2
fi
[[ -n "${BUILT:-}" ]] || "$root/bin/build.sh" all 0.0.0-dev >/dev/null # the sites share dist/
if [[ "$target" == all ]]; then
    # shellcheck disable=SC2086 # one word per site
    side_by_side "${BASH_SOURCE[0]}" $all_sites || status=1
    if wanted ui-clipboard; then
        # It copies on a WordPress site: after the suites of that site, which change the settings.
        echo "##### joomla, joomla54, joomla-php85: ui-clipboard"
        declare -A marks=()
        for site in $all_sites; do marks[$site]="$(log_mark "$site")"; done
        ONLY=ui-clipboard side_by_side "${BASH_SOURCE[0]}" joomla joomla54 joomla-php85 || { status=1; echo "FAIL ui-clipboard"; }
        for site in $all_sites; do silent "$site" "copying and pasting" "${marks[$site]}" || status=1; done
    fi
    exit "$status"
fi
runs "$target"
since="$(log_mark "$target")"
copied_on="$([[ "$target" == joomla-php85 ]] && echo wordpress-php86 || echo wordpress)"
install_plugin "$target"
[[ "$target" == wordpress* || -n "${BUILT:-}" ]] || install_plugin "$copied_on" # the clipboard suite copies there
sleep 3 # OPcache looks at files again every 2 s

if [[ "$target" == wordpress* ]]; then
    [[ "${BROWSER:-chrome}" != chrome ]] || suite "$target" wp-cli
else
    suite "$target" joomla
fi
suite "$target" ui-conflict
suite "$target" ui-panel
suite "$target" ui-keyboard
suite "$target" rights
[[ "$target" == wordpress* || -n "${BUILT:-}" ]] || suite "$target" ui-clipboard
silent "$target" "in the suites" "$since" || status=1
exit "$status"
