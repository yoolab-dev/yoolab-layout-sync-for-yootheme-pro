#!/usr/bin/env python3
"""What happens when the plugin breaks. Each file of the installed copy is taken away or cut short, as an update that stopped
halfway does; some of its functions throw; its tables are gone. Every time: visitors get the page, and the theme settings, a
library item and a page can be saved. Only the history may miss an entry. All of it is undone again, also when the script stops.

Usage: python3 tests/e2e/faults.py <wordpress|joomla|joomla54|wordpress-php86|joomla-php85|all>   (all: the five at the same time)
  Installs dist/'s zip of VERSION (default 0.0.0-dev) first.
"""

import base64
import json
import re
import signal
import subprocess
import sys
import time
from pathlib import Path

if sys.argv[1:2] == ["all"]:
    sites = [subprocess.Popen([sys.executable, __file__, target, *sys.argv[2:]]) for target in ("wordpress", "joomla", "joomla54", "wordpress-php86", "joomla-php85")]
    signal.signal(signal.SIGTERM, lambda *_: [one.terminate() for one in sites])
    sys.exit(max(abs(one.wait()) for one in sites))

sys.path.insert(0, str(Path(__file__).parent))
import site_under_test as site  # noqa: E402
from site_under_test import (  # noqa: E402
    ENTRY, JOOMLA, PLUGIN, TARGET, Session, check, cut_short, database, events, hide, inject, log_mark, php_log, repair, shell, yt)


def look(name, locked=False, panel=True, recorded=("config", "library", "page"), refused=True, logged=True):
    """locked: the plugin could not start; recorded: what the history still gets; refused: a tab with old settings is still turned away."""
    print(f"{TARGET}: {site.passed} passed, {site.failed} failed; next: {name}", file=sys.stderr, flush=True)
    mark = log_mark()
    if locked:
        panel, recorded, refused = False, (), False

    status, html = yt.Session.request(visitor, "/")
    check(f"{name}: visitors get the page", status == 200 and "</html>" in html and "injected fault" not in html, (status, html[-200:]))
    status, html = admin.request("/administrator/index.php" if JOOMLA else "/wp-admin/index.php")
    check(f"{name}: the dashboard", status == 200 and "</html>" in html and (not locked or JOOMLA or "could not start" in html), (status, html[-200:]))
    status, html, data = admin.open_customizer()
    config = data.get("config") or {}
    check(f"{name}: the customizer opens", status == 200 and config, (status, html[-200:]))
    check(f"{name}: History panel shown {panel}", ("layout-sync-history" in (data.get("panels") or {})) == panel)

    value = f"{name} {time.time()}"
    status, body = admin.save_config({**config, "layoutsync_faults": value})
    stored = site.config()
    check(f"{name}: theme settings are saved", status == 200 and stored.get("layoutsync_faults") == value, (status, body[-300:]))
    check(f"{name}: no token among the settings", "layout_sync" not in stored)
    status, body = admin.route("builder/library", {"id": "lse2e-faults", "element": {**site.layout(value), "name": value}}, "POST")
    check(f"{name}: a library item is saved", status == 200 and (site.library().get("lse2e-faults") or {}).get("name") == value, (status, body[-300:]))
    page = base64.b64encode(json.dumps({"id": PAGE, "content": site.layout(value), "collision": {"contentHash": ""}}).encode()).decode()
    status, body = admin.route("page", {"page": page, "overwrite": 1}, "POST")
    check(f"{name}: a page is saved", status == 200 and value in site.page_text(PAGE), (status, body[-300:]))

    stale = {**config, "layout_sync": {"base": "0" * 64, "tab": "another"}, "layoutsync_faults": "stale"}
    if not locked:
        status, body = admin.save_config(stale)
        check(f"{name}: a tab with old settings is refused {refused}", status == (409 if refused else 200), (status, body[-300:]))
    if name != "without tables":
        now = {kind: int(database(f"SELECT COALESCE(MAX(id), 0) FROM #__layoutsync_events WHERE kind = '{key}'")[0][0])
               for kind, key in (("config", "config-group"), ("library", "library"), ("page", "page"))}
        for kind, newest in now.items():
            check(f"{name}: {kind} recorded {kind in recorded}", (newest > last.get(kind, 0)) == (kind in recorded), (last, now))
        last.update(now)

    log = php_log(mark)
    if locked:
        check(f"{name}: the log says so", '"where":"boot"' in log, log[-300:])
    elif logged:
        check(f"{name}: the log names it", '"event":"failed"' in log or '"event":"record_failed"' in log, log[-300:])
    else:
        check(f"{name}: nothing failed", "_failed" not in log and '"failed"' not in log, re.findall('.*failed".*', log)[:2])
    check(f"{name}: no fatal error", "PHP Fatal" not in log, re.findall("PHP Fatal.*", log)[:1])


def tables(there):
    for table in ("events", "blobs", *(("state",) if JOOMLA else ())):
        here, away = f"#__layoutsync_{table}", f"#__away_{table}"
        # WordPress makes new, empty tables: the old ones come back over them.
        database(f"DROP TABLE IF EXISTS {here}; RENAME TABLE {away} TO {here}" if there else f"RENAME TABLE {here} TO {away}")


site.install()
repair()
admin = Session("admin")
visitor = object.__new__(Session)
visitor.opener = yt.urllib.request.build_opener()
PAGE = site.new_page()
last = {}

ADAPTER = "modules/layoutsync-joomla/src/" if JOOMLA else "modules/layoutsync-wordpress/src/"
PLATFORM = ADAPTER + ("JoomlaPlatform.php" if JOOMLA else "WordpressPlatform.php")
STORE = ADAPTER + ("JoomlaStore.php" if JOOMLA else "WpdbStore.php")
CORE = "modules/layoutsync/src/"
FAULTS = (  # file, function, what changes
    (CORE + "History.php", "record", {"recorded": ()}),
    (CORE + "History.php", "storage", {"recorded": ("config", "page")}),
    (CORE + "Items.php", "config", {"recorded": ("library", "page")}),
    (CORE + "PageLayout.php", "extract", {"recorded": ("config", "library")}),
    (CORE + "Json.php", "encode", {"recorded": ()}),
    (CORE + "Settings.php", "fromArray", {"refused": False}),
    (CORE + "ConflictGuard.php", "accepts", {"refused": False}),
    (CORE + "ConflictGuard.php", "tab", {"refused": False}),
    (CORE + "ConflictGuard.php", "hash", {"refused": False}),
    (PLATFORM, "storedConfigRaw", {"refused": False}),
    (PLATFORM, "lastConfigWriter", {"refused": False}),
    (PLATFORM, "userName", {}),
    (PLATFORM, "currentUser", {"recorded": ()}),
    (PLATFORM, "loadSettings", {"refused": False}),
    (PLATFORM, "canView", {"panel": False}),
    (STORE, "add", {"recorded": ()}),
    (STORE, "putBlob", {"recorded": ()}),
    *(((ADAPTER + "Maintenance.php", "maybePrune", {}),) if JOOMLA else ()),
)
try:
    site.look_at_files(every_request=True)
    look("healthy", logged=False)
    for file, function, changes in FAULTS:
        inject(file, function)
        look(f"fault in {Path(file).stem}::{function}", **changes)
        repair()
    tables(False)
    try:
        # WordPress finds out with the first save and makes the tables again with the next request.
        look("without tables", refused=not JOOMLA)
        if not JOOMLA:
            check("without tables: made again", len(events()) > 0, events())
    finally:
        tables(True)
    # Updates.php is WordPress's update notice alone: without it the plugin works as before.
    files = [f for f in shell(f"cd {PLUGIN} && find modules -name '*.php' | sort").split() if not f.endswith("/Updates.php")]
    files += [ENTRY] if JOOMLA else []
    for file in [*files, "modules"]:
        hide(file)
        look(f"without {file}", locked=True)
        repair()
    for file in files:
        cut_short(file)
        look(f"with half of {file}", locked=True)
        repair()
    look("repaired", logged=False)
finally:
    repair()
    site.look_at_files(every_request=False)
    site.drop_page(PAGE)
    admin.route("builder/library", method="DELETE", query={"id": "lse2e-faults"})
print(f"{TARGET} faults: {site.passed} passed, {site.failed} failed")
sys.exit(1 if site.failed else 0)
