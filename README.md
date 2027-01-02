# Yoolab Layout Sync for YOOtheme Pro

Version history, restore and a concurrent-save guard for YOOtheme Pro: theme settings, templates,
library items and page layouts. Open source (MIT). Not affiliated with or endorsed by YOOtheme GmbH; "YOOtheme" is a trademark of
its owners.

**Website:** [yoolab.dev/plugins/layout-sync](https://yoolab.dev/plugins/layout-sync/) · **Guide:** [yoolab.dev/docs/layout-sync](https://yoolab.dev/docs/layout-sync/)

## Requirements

| | Minimum | Tested on |
|---|---|---|
| YOOtheme Pro | 5.0.60 (older 5.0.x have critical security flaws) | 5.0.60 |
| WordPress | 7.2 | 7.2 |
| Joomla | 5.4.12 or 6.2.2, on MySQL or MariaDB | 5.4.12, 6.2.2 |
| PHP | 8.4 | 8.4 |

## Install and update

Download the zip for your CMS from the
[latest release](https://github.com/yoolab-dev/yoolab-layout-sync-for-yootheme-pro/releases/latest) and
install it like any plugin. The history starts with the next change.

- **Joomla** offers new versions in the extension manager from 0.3.0 on. Coming from 0.1.0 or
  0.2.0, install the new zip over the old one once.
- **WordPress, coming from 0.3.0 or older:** the plugin has a new name and folder, so WordPress lists
  the older copy as a second plugin. Install and activate the new one, then deactivate and delete
  the older one, in that order: the history and settings are kept. If you delete the older copy
  while the new one is not active, its settings go with it, and the history too if "Delete the
  history when the plugin is uninstalled" is on.
- **WordPress** shows new versions on the plugins screen from 0.5.0 on, with "update now" and automatic updates (off until
  you turn them on). Coming from 0.4.x, upload the new zip over the old one once. The history is kept.
- **Is the file ours?** Compare it with `SHA256SUMS` of the release, or ask GitHub which commit built it:
  `gh attestation verify <file> --repo yoolab-dev/yoolab-layout-sync-for-yootheme-pro` (from 0.5.0).

## What it does

- **History.** Every write is split into items: settings groups, templates, library items, and
  page layouts. Each changed item gets an event (who, when, which tab, before/after). Equal
  content is stored once (sha256, gzip), so repeated values cost one small row. The API key is
  never versioned.
- **Wipe guard.** A save that empties the library or templates, or removes half or more of 4+
  items, is also recorded as one `wiped` event holding the whole map, so one restore brings it
  all back.
- **Conflict guard.** The customizer tab gets a token. A save from a tab that loaded an older
  config gets HTTP 409, with a message saying who saved and when. Reloading fixes it.
- **History panel** (customizer, Settings > History): saves grouped by write, filters (kind,
  author, date, one item), named versions, and a restore modal that previews the change
  (live → that version, element titles in the labels). After a restore it offers **Reload**, since
  the open tab still holds the old data. A recent wipe shows a banner with one-click restore.
  Rights: `edit_theme_options` (WordPress) or `core.edit` on `com_templates` (Joomla); page
  events (listing, preview, naming, restore) also need the right to edit that page/article.
  Config keys named like credentials (`mailchimp_api`, `*_token`, `*_secret`…) are never kept.
- **Restore** from the panel, WP-CLI or the Joomla console. The current value is recorded first,
  so every restore can be undone.
- **Clipboard** between pages and sites: hover a section, row, column or element in the builder
  and press Ctrl/Cmd+C; hover the target and press Ctrl/Cmd+V. Or paste an element through the
  **Clipboard** tab of the builder's "add element" modal. Media paths become absolute source URLs
  on copy and relative again on the same site; unknown element types are refused, a newer
  YOOtheme asks first, dynamic-content bindings are flagged. The pasted JSON is treated as
  untrusted: strict parsing, known keys only, bounded size and depth. A pasted `html`/`code`
  element carries its markup, exactly like a native copy. If YOOtheme changes the builder's
  internals, the clipboard turns itself off with one console warning.

```
wp layoutsync list [--kind=page] [--item=<id>] [--limit=20]
wp layoutsync show <event> [--before]       # what a restore would change
wp layoutsync restore <event> [--before]    # --before: e.g. bring back a deleted item
wp layoutsync label <event> "Before the redesign"   # never pruned
wp layoutsync prune                         # also daily: keep 50 per item + 90 days
```

Run WP-CLI with `--user=<admin>`: restores are permission-checked and attributed.

Joomla, same verbs (the console is trusted like a shell; restores are recorded as "unknown user"):

```
php cli/joomla.php layoutsync:list [--kind=page] [--item=<style>:<group>|<id>] [--limit=20] [--format=csv]
php cli/joomla.php layoutsync:show <event> [--before]
php cli/joomla.php layoutsync:restore <event> [--before]
php cli/joomla.php layoutsync:label <event> "Before the redesign"
php cli/joomla.php layoutsync:prune
```

## Settings

Customizer → Settings → History → **Layout Sync settings** (on Joomla also in the plugin
manager). Changing them needs the right to manage the plugin: `manage_options` (WordPress) or
`core.manage` and `core.edit` on `com_plugins` (Joomla: Administrators and Super Users); other customizer users see them read-only.

| Setting | Default | Notes |
|---|---|---|
| Keep per item | 50 | 5–1000; named versions are never pruned |
| Keep days | 90 | 1–3650; events newer than this are kept even past the count |
| Clipboard | on | off removes the gestures and the Clipboard tab (after a reload) |
| Conflict guard | on | off for single-editor sites that dislike reloads (after a reload) |
| Delete history on uninstall | off | otherwise the tables stay for a reinstall |

Stored in the plugin's own option `layoutsync_settings` (WordPress) or the plugin params (Joomla),
never in the theme config they protect. Out-of-range values are clamped by the server.

Pruning runs once a day: WP-Cron on WordPress; on Joomla at the end of the first request after
24 hours (`onAfterRespond`, lowest priority, after the response is sent), so no task scheduler
setup is needed. The CLI `prune` uses the same settings.

The Joomla console cannot restore **article layouts**: YOOtheme renders the article HTML with
services that need a web application. It refuses and says so; use the History panel.

## Privacy

**What is stored about people:** the number of the account that made each change, and of the last one to save the theme
settings. No name, e-mail address or IP address: the History panel reads the name from the account. When the conflict guard
refuses a save, the number of the account that saved before goes to the server's PHP error log too.

**What the versions contain:** what your pages, templates and settings held, so also personal data you published there.
Privacy requests do not search the versions.

**Where and for how long:** in your site's own database, sent to nobody. Entries stay for at least 90 days; the last 50 versions
of each item and named versions stay longer. Both numbers are settings (above).

**When someone asks for their data:**

| | WordPress | Joomla |
|---|---|---|
| Export: what they changed and when | Tools → Export Personal Data | Users → Privacy → Requests |
| Erase | Tools → Erase Personal Data | Users → Privacy → Requests |
| Text for your privacy policy | Settings → Privacy → Policy Guide | – |

Erasing takes the person off the history, and their entries then show "Unknown user". The versions stay, because they are
your site's restore points. On a WordPress network each site has its own history: answer the request on every site.

**Answer the request before you delete the account.** Both systems find the person by the e-mail address of the account. After
the account is deleted, its entries show only the number (`#12`).

## How (WordPress hooks)

| Data | Hook | Notes |
|---|---|---|
| Templates, library (option `yootheme`) | `pre_update_option_yootheme` | YOOtheme writes it at `shutdown` |
| Theme config (theme_mod `config`) | `pre_set_theme_mod_config` | runs after every `config.save` filter, so the values are final; also catches writes that bypass the customizer |
| Page layouts | `post_updated` | one call per save for the builder, the editors, REST and WP-CLI (measured); revisions are skipped |
| Guard | YOOtheme `customizer.init` (token), `config.save` at +100 (check) | the token is stripped before storing |

## How (Joomla)

| Data | Hook | Notes |
|---|---|---|
| Templates, library (`#__extensions.custom_data` of `plg_system_yootheme`) | YOOtheme `Storage` extended; compared at `onAfterRespond` HIGH | YOOtheme writes it at `onAfterRespond` NORMAL |
| Theme config (`#__template_styles.params.config`) | `config.save` at −1000 | items are `<styleId>:<group>`; writes that bypass the customizer are **not** captured |
| Article layouts | `onContentBeforeSave` / `onContentAfterSave` | builder and admin editor (measured) |
| Guard | same core listeners as WordPress | last writer per style in `#__layoutsync_state` |

Install or upgrade with the package from `bin/build.sh joomla`. Tables come from the install SQL
and, on upgrades, from `sql/updates/mysql/`. The plugin files must be writable by the web user,
or Joomla aborts the upgrade halfway.

Joomla: MySQL or MariaDB only (the install SQL and two queries are MySQL-specific). The installer
refuses any other database.

**When the plugin breaks** (an update that stopped halfway, an error in its code, a missing table), your site and YOOtheme
go on without it: pages show, the customizer opens and every save goes through. Only the history may miss a change, or the
conflict guard may let a save pass. The PHP error log names the fault as JSON (`{"plugin":"layoutsync","level":"ERROR",…}`),
and WordPress says on the dashboard when the plugin could not start. A restore that cannot be recorded is undone.

History is kept on uninstall unless the "Delete history on uninstall" setting is on (or, on
WordPress, `LAYOUTSYNC_DELETE_HISTORY_ON_UNINSTALL` is `true`). The settings themselves are always
removed on uninstall. On a WordPress network, deleting a site deletes its history too, as long as the plugin is active
for the whole network.

## Release audit

Layout Sync relies on YOOtheme internals that are not a public API (the builder's Vue components
and event bus, the save hooks, the Joomla package list the console boots). Before saying a new
YOOtheme version is supported, run `bin/audit <zip or unpacked theme>`: it greps YOOtheme's own
files for each marker and exits 1 naming what changed and which feature to re-check. It runs no
YOOtheme code. YOOtheme 5.0.60: all 12 (WordPress) / 13 (Joomla) markers pass.

## Layout

```
modules/layoutsync/            core, plain PHP 8.4 (no WordPress): Diff, Items, History, Store,
                               ConflictGuard, WipeGuard, Retention, Restorer, YOOtheme listeners,
                               Http/HistoryController (panel routes), assets/panel.js, clipboard.js
modules/layoutsync-wordpress/  Schema, WpdbStore, WordpressTarget, Recorder, Cli, Maintenance, Privacy
modules/layoutsync-joomla/     Db, JoomlaStore, JoomlaTarget, JoomlaPlatform, Recorder, Console,
                               Maintenance (daily prune), Privacy
build/wordpress/               plugin entry file, uninstall
build/joomla/                  manifest, service provider, plugin class, install script, SQL
bin/build.sh, bin/audit        packages; release audit of a YOOtheme version
tests/Unit/, tests/js/         Pest (the core, the installer's minimums, the update notice); node --test (panel, clipboard)
tests/mutation/                mutation run of the unit tests: settings, how to read it
tests/e2e/                     its own lab, browser and console suites, fault and upgrade tests
```

## Checks (all local; the e2e suites need Docker and YOOtheme Pro)

```
composer install && npm ci         # npm: axe-core for the keyboard suite, nothing of it is shipped
composer check                     # Pint, PHPStan level 10 (twice: Joomla 6, Joomla 5.4), Pest, node --test
composer mutate                    # do the unit tests notice a wrong core? Under a minute, see below
bin/audit yootheme_wp_5.0.60.zip   # does this YOOtheme still have what Layout Sync relies on?
bin/build.sh all 0.5.0             # dist/: both zips, their update files and SBOMs, SHA256SUMS; attach all of it to
                                   # every release; reproducible: same commit, same bytes
act -j check                       # a GitHub CI job, locally; the others: newest-php, mutation
pre-commit run --all-files         # gitleaks
tests/e2e/lab/setup.sh             # once: five sites with YOOtheme Pro, see below
tests/e2e/run.sh                   # every suite on the five sites at once; SUITES="ui-panel rights": only those
BROWSER=firefox PLAYWRIGHT_CLI=… tests/e2e/run.sh   # default Chrome; see "Three browsers"
python3 tests/e2e/faults.py all    # the plugin broken in every way: saves still go through (or one site, by its name)
tests/e2e/upgrade.sh               # over the last release (FROM=0.5.0), then an update offered and installed by the CMS;
                                   # a site one patch below the minimum is refused. Sites: wordpress, joomla, joomla54
```

- **What the analysis reads.** PHPStan checks the code against WordPress's and Joomla's own code and reports what they
  have deprecated; only YOOtheme (commercial) and Joomla's components are described by hand in `stubs/`.
  `composer analyse` first runs `bin/joomla-source.sh`, which downloads Joomla's official packages once, refused unless
  they match the checksums in that script, and keeps `libraries/` of each line under `vendor/`. A new Joomla patch:
  change the version and the checksum at its top.
- **Unit tests.** A deprecation, a notice or a warning fails them, on every PHP. CI runs them on PHP 8.4 and, in the
  job `newest-php`, on the newest PHP.
- **The lab.** `wordpress` and `joomla` (6.2) and `joomla54` (5.4) run PHP 8.4, the plugin's minimum; `wordpress-php86`
  and `joomla-php85` run the newest PHP that each CMS has an image for, set to report everything. Every suite runs on
  all five and fails when PHP logs anything that names the plugin: on the last two that includes deprecations and notices.
- **Keyboard and screen reader.** The plugin shows nothing to visitors; its panel and its restore dialog in the customizer
  are what a person meets. `tests/e2e/ui-keyboard.sh` runs axe-core on those two and walks the dialog with the keyboard:
  focus inside when it opens, Tab and Shift+Tab stay inside, Escape closes it unless a restore runs, the focus returns
  to the button that opened it. It does not judge YOOtheme's builder around them, nor its colours (the plugin sets none):
  what axe-core says about those is printed as a note.
- **A void run.** Chrome gives up the requests that still wait for a connection when a network address appears or
  disappears on the machine, and one does whenever a Docker container starts or stops. A suite that lost a request to the
  lab this way proves nothing: `run.sh` shows its lines marked `void|` and runs it again, three times at most. No
  other failure is repeated.
- **Three browsers.** `BROWSER=firefox` and `BROWSER=webkit` need `PLAYWRIGHT_CLI` set to a program that drives that
  browser with playwright-cli's commands.

**Languages.** English is the source and the fallback; Brazilian Portuguese, Spanish and German ship with the plugin. The
panel, the clipboard, the refused save and both consoles are in `modules/layoutsync/languages/<locale>.json` (the English
text is the key), what only WordPress shows in `build/wordpress/languages/` (after a change: `msgfmt -c -o <name>.mo
<name>.po`), what only Joomla shows in `build/joomla/language/`. `tests/Unit/TextsTest.php` fails when a text lacks a
translation.

CI (`.github/workflows/ci.yml`) runs the static checks, unit tests and the build, the unit tests on the newest PHP, and
the mutation tests; the e2e suites need YOOtheme Pro (commercial) and stay local. Actions are pinned by SHA.

**Mutation testing.** `composer mutate` changes the core and the update notice one detail at a time (`>` becomes `>=`, a
call is removed) and runs the unit tests against each of some 1050 changes. The score is the share the tests noticed: 90 %
today, and a run below the minimum in `tests/mutation/settings` fails. When it falls, a change came without a test that
would notice it going wrong; the run names each change that got through. How to read it, and which ones are known to
stay: [`tests/mutation/README.md`](tests/mutation/README.md). It runs before every push of plugin code, and CI runs
it in its own job.

**Not covered yet:**
- the 409 message shows the time in UTC, not in the site's timezone;
- restoring a page writes the layout only, so page metadata is untouched;
- Joomla config writes that bypass the customizer;
- clipboard from Joomla to WordPress (WP → WP and WP → Joomla are tested), and a render check of
  the pasted page on the front end;
- the panel's strings are English only (they go through YOOtheme's `$t`, but no translations yet);
- pasting a section or row through the "add element" modal (only elements; sections and rows
  paste with the hover gesture).
