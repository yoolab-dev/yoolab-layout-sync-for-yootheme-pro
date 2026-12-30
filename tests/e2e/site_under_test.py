"""One lab site as the tests see it: the installed plugin, its database, faults in its files, an administrator."""

import json
import os
import subprocess
import sys
import time
from datetime import datetime, timezone
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
import yt  # noqa: E402

HERE = Path(__file__).parent
TARGET = sys.argv[1]
JOOMLA = TARGET != "wordpress"
VERSION = os.environ.get("VERSION", "0.0.0-dev")
SLUG = "yoolab-layout-sync-for-yootheme-pro"
PLUGIN = "plugins/system/layoutsync" if JOOMLA else f"wp-content/plugins/{SLUG}"
ENTRY = "src/Extension/LayoutSync.php"
DATABASE = {"wordpress": "wordpress", "joomla": "joomla6", "joomla54": "joomla54"}[TARGET]
passed = failed = 0


def check(name, ok, detail=""):
    global passed, failed
    if ok:
        passed += 1
    else:
        failed += 1
        print(f"FAIL  {TARGET} {name}  -> {str(detail)[:400]}", flush=True)


def run(*args, input=None):
    done = subprocess.run([str(HERE / "lab/compose.sh"), *args], capture_output=True, text=True, input=input, stdin=None if input is not None else subprocess.DEVNULL)
    if done.returncode:
        raise RuntimeError(f"{args}: {done.stdout[-400:]} {done.stderr[-600:]}")
    return done.stdout


def shell(script, *args):
    return run("exec", "-T", TARGET, "sh", "-c", script, "sh", *args)


def wp(*args):
    return run("run", "--rm", "-T", "wp-cli", "wp", *args)


def database(statement):
    """Rows of one statement as lists of text; #__ is the site's prefix."""
    out = run("exec", "-T", "db", "mariadb", "-uroot", "-plab-local", DATABASE, "-N", "--raw", input=statement.replace("#__", PREFIX))
    return [line.split("\t") for line in out.splitlines()]


def config():
    """The stored theme settings."""
    if not JOOMLA:
        return json.loads(wp("eval", "echo (string) get_theme_mod('config', '{}');") or "{}")
    params = json.loads(database(f"SELECT params FROM #__template_styles WHERE id = {yt.STYLE}")[0][0])
    return json.loads(params.get("config") or "{}")


def library():
    if not JOOMLA:
        stored = wp("eval", "echo (string) get_option('yootheme', '{}');")
    else:
        stored = database("SELECT custom_data FROM #__extensions WHERE element = 'yootheme' AND folder = 'system'")[0][0]
    return (json.loads(stored or "{}") or {}).get("library") or {}


def events(item=None):
    """Recorded changes, newest first: item and action."""
    where = f" WHERE item = '{item}'" if item else ""
    return database(f"SELECT item, action FROM #__layoutsync_events{where} ORDER BY id DESC LIMIT 20")


def layout(text):
    return {"type": "layout", "children": [{"type": "section", "props": {}, "children": [{"type": "row", "props": {}, "children": [
        {"type": "column", "props": {}, "children": [{"type": "text", "props": {"content": text}}]}]}]}]}


def new_page():
    """A page (Joomla: article) with a builder layout; its id."""
    if JOOMLA:
        run("cp", str(HERE / "joomla-fixture.php"), f"{TARGET}:/tmp/lse2e-fixture.php")
        return int(shell("php /tmp/lse2e-fixture.php").split()[1])
    content = f"<!-- {json.dumps(layout('v1'))} -->"
    old = wp("post", "list", "--post_type=page", "--name=lse2e-faults", "--field=ID").split()
    if old:
        wp("post", "delete", *old, "--force")
    return int(wp("post", "create", "--post_type=page", "--post_status=publish", "--post_name=lse2e-faults", "--post_title=LS E2E faults",
                  f"--post_content={content}", "--porcelain"))


def drop_page(page):
    if JOOMLA:
        shell("php /tmp/lse2e-fixture.php delete")
    else:
        wp("post", "delete", str(page), "--force")


def page_text(page):
    return database(f"SELECT `fulltext` FROM #__content WHERE id = {page}" if JOOMLA else f"SELECT post_content FROM #__posts WHERE ID = {page}")[0][0]


def install():
    kind = "joomla" if JOOMLA else "wordpress"
    package = HERE.parent.parent / f"dist/{SLUG}-{kind}-{VERSION}.zip"
    if JOOMLA:
        run("cp", str(package), f"{TARGET}:/var/www/html/tmp/layoutsync.zip")
        shell("chown www-data: tmp/layoutsync.zip")
        run("exec", "-T", "-u", "www-data", TARGET, "php", "cli/joomla.php", "extension:install", "--path=tmp/layoutsync.zip", "-n")
        database("UPDATE #__extensions SET enabled = 1 WHERE element = 'layoutsync' AND folder = 'system'")  # Joomla installs plugins switched off
    else:
        run("cp", str(package), "wordpress:/var/www/html/layoutsync.zip")
        wp("plugin", "install", "/var/www/html/layoutsync.zip", "--force", "--activate", "--skip-plugins")  # also over a copy that ends every request


def log_mark():
    return datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def php_log(since):
    time.sleep(1)  # Docker collects the output with a delay
    return subprocess.run([str(HERE / "lab/compose.sh"), "logs", "--no-log-prefix", "--since", since, TARGET], capture_output=True, text=True).stdout


def repair():
    shell(f"find {PLUGIN} -depth -name '*.fault' | while read -r f; do rm -rf \"${{f%.fault}}\"; mv \"$f\" \"${{f%.fault}}\"; done")


def hide(file):
    shell(f'mv "{PLUGIN}/$1" "{PLUGIN}/$1.fault"', file)


def cut_short(file):
    shell(f'mv "{PLUGIN}/$1" "{PLUGIN}/$1.fault" && head -c $(($(wc -c <"{PLUGIN}/$1.fault") / 2)) "{PLUGIN}/$1.fault" >"{PLUGIN}/$1"', file)


def inject(file, function):
    code = r"""[, $file, $function] = $argv;
        $code = preg_replace("/(function {$function}\([^{;]*\{)/", "$1 throw new \\Error('injected fault');", file_get_contents($file), 1, $n);
        $n === 1 || exit(1);
        rename($file, "$file.fault"); file_put_contents($file, $code);"""
    run("exec", "-T", TARGET, "php", "-r", code, f"{PLUGIN}/{file}", function)


Session = {"wordpress": yt.Session, "joomla": yt.JoomlaSession, "joomla54": yt.Joomla54Session}[TARGET]
PREFIX = shell("php -r 'include \"configuration.php\"; echo (new JConfig)->dbprefix;'").strip() if JOOMLA else "wp_"
if JOOMLA:
    yt.STYLE = int(database("SELECT id FROM #__template_styles WHERE template = 'yootheme' AND client_id = 0 ORDER BY home DESC, id LIMIT 1")[0][0])
    database("UPDATE #__guidedtours SET autostart = 0")
