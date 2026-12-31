"""One lab site as the tests see it: the installed plugin, its database, faults in its files, an administrator."""

import json
import os
import secrets
import signal
import subprocess
import sys
import time
from functools import cache
from pathlib import Path

sys.path.insert(0, str(Path(__file__).parent))
import yt  # noqa: E402

HERE = Path(__file__).parent
TARGET = sys.argv[1]
JOOMLA = not TARGET.startswith("wordpress")  # as in lib.sh: a name that starts with "wordpress" is a WordPress site
VERSION = os.environ.get("VERSION", "0.0.0-dev")
SLUG = "yoolab-layout-sync-for-yootheme-pro"
PLUGIN = "plugins/system/layoutsync" if JOOMLA else f"wp-content/plugins/{SLUG}"
ENTRY = "src/Extension/LayoutSync.php"
DATABASE = {"wordpress": "wordpress", "joomla": "joomla6", "joomla54": "joomla54", "wordpress-php86": "wordpress86", "joomla-php85": "joomla85"}[TARGET]
passed = failed = 0
signal.signal(signal.SIGTERM, lambda *_: sys.exit(1))  # so that a stopped run cleans up and repairs the site too


def check(name, ok, detail=""):
    global passed, failed
    if ok:
        passed += 1
    else:
        failed += 1
        print(f"FAIL  {TARGET} {name}  -> {str(detail)[:400]}", flush=True)


def command(*args, input=None):
    done = subprocess.run(args, capture_output=True, text=True, input=input, stdin=None if input is not None else subprocess.DEVNULL)
    if done.returncode:
        raise RuntimeError(f"{args}: {done.stdout[-400:]} {done.stderr[-600:]}")
    return done.stdout


def run(*args):
    return command(str(HERE / "lab/compose.sh"), *args)


@cache
def container(service):
    return run("ps", "-q", service).strip() or sys.exit(f"lab: {service} is not running (start it with tests/e2e/lab/setup.sh)")


def inside(*args, service=TARGET, user="", input=None):
    """Runs a command in a container of the lab; Docker itself needs half the time `compose exec` does, and there are a thousand of them."""
    return command("docker", "exec", *(["-i"] if input is not None else []), "--user", user, container(service), *args, input=input)


def shell(script, *args):
    return inside("sh", "-c", script, "sh", *args)


def wp(*args):
    return inside("wp", *args, service="wp-cli" + TARGET.removeprefix("wordpress"))  # each WordPress site has a wp-cli of its own


def database(statement):
    """Rows of one statement as lists of text; #__ is the site's prefix."""
    out = inside("mariadb", "-uroot", "-plab-local", DATABASE, "-N", "--raw", service="db", input=statement.replace("#__", PREFIX))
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
        inside("php", "cli/joomla.php", "extension:install", "--path=tmp/layoutsync.zip", "-n", user="www-data")
        database("UPDATE #__extensions SET enabled = 1 WHERE element = 'layoutsync' AND folder = 'system'")  # Joomla installs plugins switched off
    else:
        run("cp", str(package), f"{TARGET}:/var/www/html/layoutsync.zip")
        wp("plugin", "install", "/var/www/html/layoutsync.zip", "--force", "--activate", "--skip-plugins")  # also over a copy that ends every request


def log_mark():
    """Writes a line of its own into the site's log."""
    line = f"e2e-mark-{secrets.token_hex(8)}"
    shell('echo "$1" >/proc/1/fd/2', line)
    return line


def php_log(start):
    """What was logged since that line. Docker collects the output with a delay: a second line, written now, shows that nothing is missing."""
    end = log_mark()
    for _ in range(200):
        done = subprocess.run(["docker", "logs", "--since", "10m", container(TARGET)], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True, check=True)
        if start in done.stdout and end in done.stdout:
            return done.stdout.split(start, 1)[1].split(end, 1)[0]
        time.sleep(0.05)
    raise RuntimeError("the site's log does not show the lines written into it")


def look_at_files(every_request):
    """PHP looks at changed files every 2 s, and faults.py changes them all the time. Everything else runs with that default, as real sites do:
    it counts in the load test and in an update."""
    ini = "/usr/local/etc/php/conf.d/zz-e2e.ini"
    shell(f"echo opcache.revalidate_freq=0 >{ini}" if every_request else f"rm -f {ini}")
    shell("apache2ctl graceful 2>/dev/null")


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
    inside("php", "-r", code, f"{PLUGIN}/{file}", function)


Session = type("Session", (yt.JoomlaSession if JOOMLA else yt.Session,), {"BASE": yt.BASES[TARGET]})
PREFIX = shell("php -r 'include \"configuration.php\"; echo (new JConfig)->dbprefix;'").strip() if JOOMLA else "wp_"
if JOOMLA:
    yt.STYLE = int(database("SELECT id FROM #__template_styles WHERE template = 'yootheme' AND client_id = 0 ORDER BY home DESC, id LIMIT 1")[0][0])
    database("UPDATE #__guidedtours SET autostart = 0")
