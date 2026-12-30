#!/usr/bin/env bash
# Every suite on Layout Sync's own lab (tests/e2e/lab: WordPress, Joomla 6 and Joomla 5.4 with YOOtheme Pro).
# Start it once with tests/e2e/lab/setup.sh. Builds the plugin and installs it on the three sites first.
#
# Usage: tests/e2e/run.sh [wordpress|joomla|joomla54|all]   (default: all, one after the other)
#   BROWSER, PLAYWRIGHT_CLI: another browser, see suite.sh. SUITES="ui-panel rights": only those.
#   faults.py and upgrade.sh run on their own.
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
target="${1:-all}"
[[ "$target" =~ ^(wordpress|joomla|joomla54|all)$ ]] || { echo "e2e: unknown target '$target'" >&2; exit 2; }
sites="$target"
[[ "$target" != all ]] || sites="wordpress joomla joomla54"

# shellcheck source=tests/e2e/lib.sh
source "$here/lib.sh"
"$root/bin/build.sh" all 0.0.0-dev >/dev/null
# The clipboard suite copies on WordPress, whatever the target.
for site in wordpress ${sites/wordpress/}; do
    install_zip "$site" "$root/dist/$slug-$([[ $site == wordpress ]] && echo wordpress || echo joomla)-0.0.0-dev.zip"
    switch "$site" on
done
sleep 3 # OPcache looks at files again every 2 s

status=0
for site in $sites; do
    suites="$([[ $site == wordpress ]] && echo "wp-cli ui-conflict ui-panel rights" || echo "joomla ui-conflict ui-panel ui-clipboard rights")"
    for suite in $suites; do
        [[ -z "${SUITES:-}" || " $SUITES " == *" $suite "* ]] || continue
        echo "##### $site: $suite"
        TARGET="$site" "$here/$suite.sh" || { status=1; echo "FAIL $site: $suite"; }
    done
done
exit "$status"
