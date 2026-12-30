#!/usr/bin/env python3
"""Does the installed plugin do its work? For upgrade.sh, which installs it and compares versions.

Usage: python3 tests/e2e/works.py <wordpress|joomla|joomla54> <prepare|on|off|kept>
  prepare: a setting and a named version, once · on: a save is recorded, a tab with old settings is refused
  off: YOOtheme alone · kept: prints what an update must not change (the setting and the named version)
"""

import json
import sys
import time
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
from site_under_test import JOOMLA, Session, database, events, wp  # noqa: E402

mode = sys.argv[2]
if mode == "kept":
    stored = database("SELECT params FROM #__extensions WHERE element = 'layoutsync' AND folder = 'system'")[0][0] if JOOMLA \
        else wp("option", "get", "layoutsync_settings", "--format=json").strip()
    versions = database("SELECT e.id, e.kind, e.item, e.action, e.label, HEX(b.data) FROM #__layoutsync_events e"
                        " JOIN #__layoutsync_blobs b ON b.hash = e.after_hash WHERE e.label IS NOT NULL ORDER BY e.id")
    print(json.dumps([json.loads(stored), versions], sort_keys=True))
    sys.exit(0)

admin = Session("admin")
_, _, data = admin.open_customizer()
config = data.get("config") or {}
panel = "layout-sync-history" in (data.get("panels") or {})
value = f"works {time.time()}"
if mode == "off":
    status, _ = admin.save_config({**config, "layoutsync_works": value})
    sys.exit(0 if status == 200 and not panel and "layout_sync" not in config else f"save {status}, panel {panel}")
status, body = admin.save_config({**config, "layoutsync_works": value})
newest = events()[0]
if mode == "prepare":
    admin.route("layout-sync/settings/save", {"settings": {"keep": 77, "days": 123}}, "POST")
    database("UPDATE #__layoutsync_events SET label = 'E2E keep' ORDER BY id DESC LIMIT 1")
    sys.exit(0)
other = {**config, "layout_sync": {"base": "0" * 64, "tab": "another"}, "layoutsync_works": "stale"}
stale, _ = admin.save_config(other)
ok = panel and status == 200 and newest[0].endswith("layoutsync_works") and stale == 409
sys.exit(0 if ok else f"panel {panel}, save {status} {body[:200]}, recorded {newest}, a stale save {stale}")
