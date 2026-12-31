#!/usr/bin/env bash
# Every suite on Layout Sync's own lab (tests/e2e/lab: WordPress, Joomla 6 and Joomla 5.4 with YOOtheme Pro).
# Start it once with tests/e2e/lab/setup.sh. Builds the plugin and installs it first.
#
# Usage: tests/e2e/run.sh [wordpress|joomla|joomla54|all]   (default: all, at the same time; the output comes site by site)
#   BROWSER, PLAYWRIGHT_CLI: another browser, see suite.sh. SUITES="ui-panel rights": only those.
#   The wp-cli suite needs no browser: it runs with Chrome only. faults.py and upgrade.sh run on their own.
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
target="${1:-all}"
[[ "$target" =~ ^(wordpress|joomla|joomla54|all)$ ]] || { echo "e2e: unknown target '$target'" >&2; exit 2; }

# shellcheck source=tests/e2e/lib.sh
source "$here/lib.sh"
status=0
wanted() { [[ -z "${SUITES:-}" || " $SUITES " == *" $1 "* ]]; }
suite() { # <site> <suite>
    wanted "$2" || return 0
    echo "##### $1: $2"
    TARGET="$1" "$here/$2.sh" || { status=1; echo "FAIL $1: $2"; }
}
install_plugin() { # <site>
    install_zip "$1" "$root/dist/$slug-$([[ $1 == wordpress ]] && echo wordpress || echo joomla)-0.0.0-dev.zip"
    switch "$1" on
}

[[ -n "${BUILT:-}" ]] || "$root/bin/build.sh" all 0.0.0-dev >/dev/null # the sites share dist/
if [[ "$target" == all ]]; then
    side_by_side "${BASH_SOURCE[0]}" wordpress joomla joomla54 || status=1
    if wanted ui-clipboard; then
        # It copies on WordPress: after the suites of that site, which change the settings.
        echo "##### joomla, then joomla54: ui-clipboard"
        side_by_side "$here/ui-clipboard.sh" joomla joomla54 || { status=1; echo "FAIL ui-clipboard"; }
    fi
    exit "$status"
fi
install_plugin "$target"
[[ "$target" == wordpress || -n "${BUILT:-}" ]] || install_plugin wordpress # the clipboard suite copies there
sleep 3 # OPcache looks at files again every 2 s

if [[ "$target" == wordpress ]]; then
    [[ "${BROWSER:-chrome}" != chrome ]] || suite wordpress wp-cli
else
    suite "$target" joomla
fi
suite "$target" ui-conflict
suite "$target" ui-panel
suite "$target" rights
[[ "$target" == wordpress || -n "${BUILT:-}" ]] || suite "$target" ui-clipboard
exit "$status"
