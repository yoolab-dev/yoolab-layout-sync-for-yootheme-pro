# Changelog

All notable changes to this project are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## [Unreleased]

### Added

- **Brazilian Portuguese, Spanish and German.** The History panel, its restore dialog and settings, the clipboard, the
  message of a refused save, the plugin options in Joomla, the notices, the privacy texts in WordPress and the answers
  of both consoles now appear in the administrator's language, and so do the messages of the Joomla installer. Other
  regions of these languages (Portugal, Mexico, Austria) get the same texts in the customizer and on WordPress, and
  every other language stays in English.

### Changed

- The list of changes before a restore names the elements in the language of the customizer, as the builder does.
- The note about dynamic content after a paste says "1 binding" or "2 bindings", no longer "binding(s)".

## [0.5.1] - 2026-12-31

### Changed

- **WordPress 7.2 or newer is now required**, the latest version today (it was 6.7). A site on an older WordPress keeps the
  version it has and gets no more updates of this plugin, security fixes included, until it updates WordPress. WordPress
  does not install this version on an older one, and says which version the site runs and which one is needed. Joomla
  stays as it was: 5.4.12 on Joomla 5 and 6.2.2 on Joomla 6. PHP 8.4 stays.
- **Joomla 6.0 and 6.1 are no longer offered an update that would not install.** The installer asks for the latest patch of
  the site's own Joomla line, 5.4.12 on Joomla 5 and 6.2.2 on Joomla 6, and says which version the site runs and which one
  it needs; that is as before. But the update file named every Joomla 6, so a site on 6.0 or 6.1 was shown an update and
  then refused. It now names Joomla 5.4 and Joomla 6.2 or newer only. Such a site keeps the plugin it has and gets no
  more updates, security fixes included, until it updates Joomla.
- The code is now checked against WordPress's and Joomla's own code, on both Joomla lines, and for functions they have
  deprecated; it was checked against signatures written by hand. Where a CMS promises less than those signatures did, the
  code now checks what it gets. Nothing changes on your site.
- Development: the unit tests are now tested themselves. `composer mutate` puts some 1050 small faults into the core and the
  update notice, one at a time, and fails when the tests notice fewer than 90 % of them. Nothing changes on your site.
- Development: a deprecation or a notice now fails the unit tests on every PHP. The test lab has two more sites, a
  WordPress on PHP 8.6 and a Joomla on PHP 8.5, where every suite fails when PHP reports anything about the plugin. The
  upgrade test proves on real sites that a site one patch below the minimum is refused. The lab's images get their updates
  like every other dependency. Nothing changes on your site.

### Fixed

- **Closing the restore dialog no longer fills the browser's console with errors.** Every time the dialog closed (Cancel, the
  Escape key, or after a restore) it was hidden dozens of times in Chrome and hundreds of times in Firefox, each with a script
  error. In Firefox the dialog sometimes stayed on the screen, and in every browser the customizer kept the mark of an open
  dialog until you reloaded it. The dialog now closes once and is gone.
- **The restore dialog works with the keyboard.** When it closes, the focus is back on the button that opened it; it used
  to be lost, and you had to find your place in the list again. Tab and Shift+Tab stay in the dialog: Shift+Tab used to
  move into the preview of the site, and from there the Escape key no longer closed the dialog. While a restore runs, and
  after one that fails, the keyboard stays in the dialog too. A long list of changes can be scrolled with the arrow keys
  in every browser; Safari used to skip it.
- **Screen readers say what they are on.** The restore dialog is announced by its title, and the two number fields of
  the settings by their labels. Before, none of them had a name.

## [0.5.0] - 2026-12-30

**This version needs PHP 8.4 or newer.** On Joomla, look under *System → System Information*; on WordPress, under
*Tools → Site Health → Info → Server*. With PHP 8.3, ask your host to switch the site to 8.4 first. Until then your site
stays on 0.4.1, which keeps working but gets no more updates, security fixes included.

### Added

- **Notice of new versions on WordPress.** The plugins screen shows new releases, with WordPress's own "update now" and
  automatic updates (off until you turn them on). The downloaded file must match the checksum of the release, or nothing
  is installed. Versions up to 0.4.1 do not look for updates on WordPress: install this one by hand, once. Joomla already
  shows new releases under *System → Update → Extensions*.
- Each release comes with a list of what is inside it (SBOM, CycloneDX format) and a signed record of how it was built.
- **WordPress: personal data requests.** Tools → Export Personal Data now lists what a person changed and when.
  Erase Personal Data takes that person off the history and keeps the versions, so you lose no restore point.
- **WordPress: suggested text for your privacy policy** (Settings → Privacy → Policy Guide), with the number of days
  and versions your site keeps.
- **Joomla: the same for requests in Users → Privacy.**
- README: a "Privacy" section with what is stored about people, where and for how long.

### Changed

- **WordPress 6.7 or newer is required** (it was 6.4).
- **PHP 8.4 or newer is required** (it was 8.3). Neither CMS installs this version on an older PHP.
- **A fault in the plugin never stops a save or a page.** After an interrupted update or an error in its code, your site and
  YOOtheme go on without it, and WordPress says so on the dashboard. The history may miss changes until it is repaired.
- **Author:** Yoolab (https://yoolab.dev, hello@yoolab.dev) in the plugin headers and the licence. Nothing changes on your site.
- History entries without a person show "Unknown user" instead of "System" ("console" in the Joomla console). They were
  made without signing in, or by someone whose data you erased.

### Fixed

- **A restore that could not be recorded** stayed in place without a way back. It is now undone, and you see an error.
- **WordPress:** when the history's tables were missing, nothing was recorded and nothing said so. The plugin now creates
  them again.
- **Joomla on PostgreSQL:** the plugin installed without a warning, then never recorded anything. The installer now refuses
  and says why. Layout Sync needs MySQL or MariaDB; if you have it on PostgreSQL, uninstall it.
- **WordPress networks:** deleting a site left its history behind in the database. It is now deleted with the site, as long
  as the plugin is active for the whole network.
- **Joomla:** the update list now shows how serious a security fix is, also when you skipped the version that had it.
- **Joomla:** the plugin no longer relies on three outdated Joomla functions, one of which Joomla 7 removes.

## [0.4.1] - 2026-12-28

### Security

- **With Yoolab White Label:** an agency's client could bring back an earlier value of a setting White
  Label keeps for the agency (image formats and quality, for example) from the history. Those
  settings can now only be restored by the agency. The API key was never in the history.
- **Joomla:** the history of a permanently deleted article was open to anyone who may edit articles
  in general, even when its category was closed to them. It now also needs the right to manage plugins
  (Administrators and Super Users by default).
- **Joomla:** a Manager could change the Layout Sync settings, which decide how long the history is
  kept, and remove version names. Both now need the right to open the plugin manager, as documented.

## [0.4.0] - 2026-12-24

Tested with YOOtheme Pro 5.0.60 on WordPress 7.2 (multisite too) and Joomla 6.2.2, PHP 8.4,
including the move from 0.3.0; browser suites on Chrome only.

### Changed

- **The plugin is now called Yoolab Layout Sync for YOOtheme Pro** (on Joomla: System - Yoolab Layout
  Sync for YOOtheme Pro). Nothing else changes in how it works.
  - **WordPress:** the folder and text domain are now `yoolab-layout-sync-for-yootheme-pro`, so an
    earlier copy (folder `layout-sync`) shows as a second plugin. Activate the new one, then
    deactivate and delete the older one: the history and settings are kept. The new copy waits, and
    says so, while both are active.
  - **Joomla** updates in place and offers this version by itself from 0.3.0 on.
- Release files are named `yoolab-layout-sync-for-yootheme-pro-<cms>-<version>.zip`.
- The repository is now `yoolab-dev/yoolab-layout-sync-for-yootheme-pro`; the old links redirect.

## [0.3.0] - 2026-12-24

Tested with YOOtheme Pro 5.0.60 on WordPress 7.2 and Joomla 6.2.2 (PHP 8.4) and Joomla 5.4.12
(PHP 8.3); browser suites on Chrome only.

### Added

- **Joomla: update notices.** The plugin now has an update feed, so Joomla's extension manager
  offers new versions. Versions 0.1.0 and 0.2.0 have no feed: update those by hand once. If you
  still run 0.1.0, do it now: it has the clipboard XSS fixed in 0.2.0.

### Changed

- **Minimum YOOtheme Pro is 5.0.60**, the release that fixes a critical flaw in YOOtheme itself
  (CVE-2026-154967, code execution without a login). This is the version we test and support; the
  plugin does not refuse to run on an older one.
- **Joomla: installing or updating needs Joomla 5.4.12 / 6.2.2 or newer**, the releases that fixed
  the critical 2026 core advisories. Older sites get a message and nothing is changed.

### Fixed

- The daily prune could delete the content of a version saved at the same moment, which made that
  version impossible to restore. A version whose content cannot be stored is no longer listed.
- History panel: after a failed restore the button stayed disabled; now you can try again. The
  dialog also stays open until the restore ends, so its result is always shown.
- History panel: changing filters quickly could show the list of the previous filter, and "Load
  older" could repeat versions saved in the meantime.
- WordPress multisite: deleting the plugin now cleans up every site, each following its own
  "Delete the history" setting, instead of the current site only.
- WordPress: one database query less on every page load.

## [0.2.0] - 2026-12-13

Security release: update from 0.1.0. Tested with YOOtheme Pro 5.0.58, WordPress 7.2 and
Joomla 6.2.2 on PHP 8.4 (browser suites on Chrome only).

### Security

- **Clipboard: pasted text could run script in the customizer (XSS).** A copy shared by someone
  else could carry HTML in a node name or in its YOOtheme version, and UIkit showed it as HTML in
  the "Pasted" / "Copied" notifications and in the "newer YOOtheme" dialog. Every message is now
  escaped, the version must look like a version, and the source must be an http(s) URL.
  Affects 0.1.0; update before pasting copies from sites you do not control.
- **Joomla: page history needs the right to edit that article.** Template rights alone let a
  user list article titles and preview article content they cannot otherwise access. The list,
  the preview and naming now check the same right as restoring the article (`core.edit`, or
  `core.edit.own` for the author). WordPress pages use `edit_post`.
- **Credentials are no longer kept in the history.** Config keys named like secrets
  (`mailchimp_api`, `cmonitor_api`, `*_token`, `*_secret`, `*_password`…) are not versioned, and
  the next daily prune (or `prune` from the CLI) deletes those already recorded, named versions
  included.
- **Settings need the right to manage the plugin:** `manage_options` on WordPress, `core.edit`
  on `com_plugins` on Joomla (the same right as the plugin manager). Removing a version's name
  needs it too, since that lets the version be pruned. Other users see the settings read-only.

### Fixed

- Restoring a page to a version that had no builder layout is refused: only the layout is in the
  history, so the restore would have emptied the page.
- Joomla: if the conflict guard's own table cannot be read or written, saves go through and the
  error is logged, instead of every customizer save failing.
- Writes back to the theme config, templates, library and pages stop with an error if the data
  cannot be encoded, instead of writing an empty value.
- Clipboard: a paste that fails because YOOtheme's builder changed turns the clipboard off with a
  message, instead of failing silently on every paste. Element items paste only into their own
  element type (`list_item` into `list`). Blocked browser storage no longer throws on every
  pointer move.

### Changed

- **Requires PHP 8.3 or newer** (was 8.1). PHP 8.1 is out of support and 8.2 ends on 2026-12-31. WordPress refuses to activate the plugin on older PHP (`Requires PHP`); on Joomla the installer now refuses to install or update it there.
- **Author:** now stated in the WordPress plugin header and the
  Joomla manifest, which showed no author before.

## [0.1.0] - 2026-12-11

First release, for YOOtheme Pro 5.0.x on WordPress and Joomla (PHP 8.1+). Licensed MIT. Below
1.0, a minor version may still change stored data; the changelog will say so.

Tested with YOOtheme Pro 5.0.56, WordPress 7.1.5 and Joomla 6.2.2 on PHP 8.4 (browser suites on
Chrome only).

### Added

- **History** of every YOOtheme write, split into items: settings groups, templates, library
  items and page/article layouts. Each change records who, when, which tab, before and after.
  Equal content is stored once (sha256, gzip). The YOOtheme API key is never versioned.
- **Wipe guard:** a save that empties the library or templates, or removes half or more of 4+
  items, is also recorded as one `wiped` event, so one restore brings everything back.
- **Conflict guard:** a save from a customizer tab that loaded older settings is refused
  (HTTP 409) with who saved and when; reloading fixes it.
- **History panel** in the customizer (Settings › History): saves grouped by write, filters,
  named versions, a restore preview, a Reload prompt after a restore and a banner for a recent
  wipe.
- **Restore** from the panel, WP-CLI (`wp layoutsync …`) or the Joomla console
  (`layoutsync:…`). The current value is recorded first, so every restore can be undone. The
  Joomla console refuses article layouts (they need a web request); the panel restores them.
- **Clipboard** between pages and sites: Ctrl/Cmd+C / Ctrl/Cmd+V on a hovered node, or the
  Clipboard tab of the "add element" modal. Pasted JSON is parsed strictly and treated as
  untrusted; media paths are rewritten for the target site. Turns itself off if YOOtheme's
  builder internals change.
- **Settings:** retention (count and days), clipboard and conflict guard on/off, delete history
  on uninstall. In the panel; on Joomla also in the plugin manager.
- **Retention:** keep the latest 50 events per item and everything from the last 90 days; named
  versions are kept forever. Runs daily (WP-Cron; on Joomla after the first request each day)
  and from the CLI.
- **Uninstall** keeps the history unless "delete history on uninstall" is on.
- **`bin/audit`:** checks a YOOtheme release for the internals Layout Sync relies on.
