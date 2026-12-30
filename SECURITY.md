# Security policy

Please report vulnerabilities **privately**, never in a public issue.

- Use this repository's private vulnerability reporting: "Security" tab, then "Report a
  vulnerability".
- No GitHub account? Write to security@yoolab.dev.
- Include the affected version, the CMS (WordPress / Joomla), the YOOtheme Pro version, and the
  steps to reproduce.

You will get an acknowledgement within 7 days. Fixes are released as patch versions and credited
unless you ask otherwise.

## Supported versions

Only the latest release gets security fixes. Update before you report, if you can.

## Scope notes

- **History content** is written only by server-side save hooks. No route accepts stored content
  from the browser; a report that a user can plant or read history they have no right to is in scope.
- **Viewing the history** requires `edit_theme_options` (WordPress) or `core.edit` on
  `com_templates` (Joomla), checked again by every route. Page events (list, preview, naming)
  also need the right to edit that page.
- **Changing the settings or removing a version's name** requires `manage_options` (WordPress) or
  `core.manage` and `core.edit` on `com_plugins` (Joomla: the plugin manager asks for both).
- **Restore** requires the same right as the save it replays (`edit_theme_options` /
  `core.edit` on `com_templates` for theme data; for a page, `edit_post` on WordPress and
  `core.edit`, or `core.edit.own` as the article's author, on Joomla). The history of a Joomla article
  deleted for good needs `core.edit` on `com_content` and the right to change the settings. Settings that
  Yoolab White Label keeps for the agency can only be restored by the agency.
- **Settings** are clamped server-side; turning the conflict guard off is an admin decision and
  only removes the stale-tab check, never a permission check.
- **Clipboard** payloads come from other sites and are untrusted. They are parsed as JSON and only
  inserted as builder nodes of known element types; elements that carry markup by design (HTML,
  code) behave exactly like a native YOOtheme copy. Text from a payload shown in a notification or
  dialog is HTML-escaped (UIkit renders those as HTML).
- The plugin never stores, logs or diffs the YOOtheme API key or config keys named like
  credentials (`*_api`, `*apikey`, `*_token`, `*_secret`, `*_password`).

- **Faults never stop a save.** When the conflict guard or the history breaks, the save goes through and the PHP error log
  names the fault: this plugin protects against accidents, not against people. Rights are not affected: a check that fails
  refuses the restore.
- **External requests:** only one, to GitHub, for new versions of the plugin: WordPress twice a day at most, Joomla through
  its own updater. The downloaded file must match the checksum of the release.

## Security fixes

Each release lists its own under "Security" in [CHANGELOG.md](CHANGELOG.md).
