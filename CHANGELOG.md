# Changelog

All notable changes to the JumpServer Integration Dashboard plugin (`integrasipaman`) for GLPI 11 are
documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Author: Teguh DHAMAR.

This changelog starts at 4.11.0. For earlier releases, see the release's deploy checklist in the source repository
(`docs/vX.Y.Z-deploy-checklist.md`) and its git tag.

## [4.18.0] — 2026-12-31

Final of `4.18.0-rc2` (version only), accepted by the owner: the Vault export page with its two CSV files for
grcmanager (source PAM), and the metadata-only account pull behind it.

## [4.18.0-rc2] — 2026-12-30

Plugin code identical to `4.18.0-rc1` (staging PASS on 2026-12-30). Tests only: `entitlement_pull_test.php` and
`report_query_test.php` pin the timezone to UTC; they failed under a non-UTC `date.timezone` (Asia/Jakarta) because
their expected values were written as UTC.

## [4.18.0-rc1] — 2026-12-30

### Added

- **Vault export** (new page, menu option `vaultexport`; owner, 2026-12-30): JumpServer as the "Privileged access
  management (PAM) solution" of grcmanager's Privileged accounts page. Two CSV files, with column names grcmanager's
  import recognises, to import there with the source "PAM":
  - **Vault members**: every JumpServer user with an email address (ID, Email, Name, Role, Status, Collections, MFA).
    Role is `admin` for the JumpServer roles of the Admin users review settings, else `user`; a disabled or expired
    user is `revoked`; Collections are the user groups. A user without an email is counted on the page and left out,
    because grcmanager identifies a member by email.
  - **Vault items**: the accounts JumpServer keeps on its assets, privileged ones by default, all on request (ID,
    Name "asset / account", Collection, Username, Address, Date changed, Created, Holders). Holders are the people a
    live permission rule lets use the account on its asset (directly or through a group; `@ALL`, `@USER` or the
    account listed), by email, else by login. Expired and inactive rules do not count.
  - Nothing is written to grcmanager (hub rule A: writes go through grcbridge only), and no JumpServer call is made
    by the page.
- **Account pull** in the weekly entitlement run: `GET /api/v1/accounts/accounts/`, stored in the new table
  `glpi_plugin_jumpserver_accounts`. Metadata only: the pull copies a fixed list of fields (id, name, username,
  privileged, is_active, date_change_secret, date_created, the asset's id, name and address); a secret the API sends is
  never read or stored. An incomplete answer keeps the previous snapshot. The JumpServer API key needs the right to
  list accounts.
- The user pull also stores `email` and `mfa_level` (new columns of `glpi_plugin_jumpserver_jmsusers`; `-1` when
  JumpServer does not send the level).
- Uninstall drops the new table.

## [4.17.1] — 2026-12-30

Final of `4.17.1-rc1` (version only), tested by the owner: an approval within its period offers only Need review,
which needs a comment, records "Needs review" and makes the row due again.

## [4.17.1-rc1] — 2026-12-30

### Changed

- Admin users review: an account whose latest decision is **Access approved**, still within the review period, no
  longer offers Access approved again (owner, 2026-12-30). A second click recorded a second approval and restarted the
  period without a review. Such a row now offers one button, **Need review**, which records the decision "Needs
  review" with a required comment. The row is then due again (not counted as reviewed) and offers Access approved,
  To change and To remove. Rows that are To change, To remove, never reviewed or due again keep the three buttons.
  The server applies the same rule, so a stale page cannot record a second approval.

## [4.17.0] — 2026-12-30

Final of `4.17.0-rc5` (version only), checked by the owner in production. It contains everything since 4.16.2,
listed under the release candidates below:

- Shared suite code: ConfigTab r7 (plugin version box, 4.16.3-rc1), loader r8 (4.16.4-rc1), parime security checks
  and ConfigTab r9 (4.16.4-rc2), and the Berkah Suite for GLPI rename, shared r10 (4.16.4-rc3).
- The Admin users review page (4.17.0-rc1).
- Admin role names that match regardless of spaces (rc2), JumpServer admin user groups (rc3), a note instead of a flag
  for fallback admins, plus session sharing evidence (rc4), and the review settings named outside the root entity
  (rc5).

## 4.17.0-rc5 (unreleased)

- Admin users review: outside the root entity, the page now states the review settings in force (both day
  counts, the admin roles and the admin user groups) and that they are changed from the root entity. Before, the
  settings section was simply not shown there, so it looked missing (owner, 2026-12-30). The settings stay
  instance-wide on purpose: the review period is one policy for the whole organisation.

## 4.17.0-rc4 (unreleased)

- **Admin users review: fallback admins and session sharing** (owner, 2026-12-30). An account on the fallback list is
  there on purpose: it works as an admin through session sharing with the sysadmin team, without being a JumpServer
  admin. For such a row, not being a JumpServer admin is now a grey note, "Admin by the fallback list (not an admin in
  JumpServer)", instead of the flag. Rows admitted by a GLPI group or by hand keep the flag.
- **Session sharing evidence.** Every row shows its session sharing over the review period: sessions it shared that
  someone joined, sessions of others it joined, and with whom (successful joins from the logs table, owners from the
  sessions table). A fallback admin that is not a JumpServer admin and has no sharing at all in the period is flagged
  "Fallback admin: no session sharing in N days". The CSV and PDF exports carry the sharing and a Notes column.

## 4.17.0-rc3 (unreleased)

- **Admin users review: JumpServer admin user groups.** Members of a JumpServer user group named in the new setting
  *JumpServer admin user groups* (Review settings, comma-separated) count as JumpServer admins, as well as accounts
  with an admin role (owner, 2026-12-30). The flag now reads "Not an admin in JumpServer (role or group)" and is
  set only when the account has neither. The JumpServer cell shows the matching group. Group names compare like the
  roles (spaces, `_`, `-` and case ignored). The setting is empty by default: group names are the site's own. The
  membership comes from `entitlement_pull` (`glpi_plugin_jumpserver_groupmembers` and `_usergroups`).

## 4.17.0-rc2 (unreleased)

- **Fixed:** the Admin users review flagged real JumpServer admins as "Not an admin role in JumpServer". The pull
  stores the role's display name, which PAMAN shows as `System Admin` (with a space), and the match only ignored
  letter case, so it matched neither default name (`SystemAdmin`, `System administrator`). Role names now compare
  without spaces, `_` or `-`, in any case (`PluginIntegrasipamanAdminReview::roleKey()`).

## 4.17.0-rc1 (unreleased)

- **Admin users review** (new page, Tools > JumpServer > Admin users review, `front/adminreview.php`, class
  `PluginIntegrasipamanAdminReview`; spec `docs/superpowers/specs/2026-12-29-admin-users-review-design.md`). One row
  per account integrasipaman treats as a JumpServer admin, which is what rates a high-risk production command MEDIUM
  instead of HIGH: user map rows with is_admin (GLPI group, fallback list or manual), plus fallback lines no command
  has used yet. Per row: why admin, GLPI user status, the JumpServer account and role, last activity, and the
  high-risk production commands lowered in 90 days.
  - Flags: not in JumpServer, disabled or expired in JumpServer, GLPI user inactive or deleted, no activity for N days,
    no admin role in JumpServer, fallback line never seen, fallback duplicate (one login on two lines), manual override.
    The JumpServer checks are off while the last user pull is more than 2 days old or empty.
  - Decisions like grcmanager's access review: Access approved / To change / To remove, a comment required for the
    last two; append-only in the new table `glpi_plugin_jumpserver_adminreviews`; "X of N reviewed" over a review
    period (a decision older than it is due again). Recording a decision needs the configuration right (UPDATE);
    viewing needs the report right.
  - Export CSV and Export PDF (print view) carry the connection, the data dates and the settings, for the grcmanager
    Periodic review ticket.
  - Settings on the page (all connections, root entity): no-activity days (90), review period days (90), JumpServer
    admin role names (`SystemAdmin, System administrator`). Config keys `adminreview_idle_days`,
    `adminreview_period_days`, `adminreview_admin_roles`.
  - The JumpServer user string and the comment are posted hex-encoded, so the WAF never sees free text.
- The user pull also stores `is_active`, `last_login` and `date_expired` (three new columns of
  `glpi_plugin_jumpserver_jmsusers`, added on upgrade; a far-future "never expires" date is stored as NULL).
- Tests: `tests/adminreview_test.php`; `jmsusers_pull_test.php` covers the three new fields; `menu_test.php` counts the
  new page and option.

## 4.16.4-rc3 (unreleased)

- **Berkah Suite for GLPI, shared r10** (rename phase 2; suite plan `docs/berkah-suite-rename-plan.md`). The
  shared suite classes now live in `lib/berkahsuite/` under the namespace `GlpiPlugin\Berkahsuite` (ConfigTab r10,
  Menu r4, AssetTab r4, loader r2), and the settings page is `front/berkahsuite.settings.php`. Hooks, the config
  context and the menu sector are named `berkahsuite`. Behaviour is unchanged:
  - the suite settings (menu label, version check) are copied once from the old `pgnsuite` context;
  - `lib/pgnsuite/` keeps only transition bridges, so a suite plugin still on r9 shows one menu and one Setup
    entry, not two;
  - r10 also reads the old hook names, and the old settings address still opens the page where this plugin had it.
- `tests/menu_test.php` pins the r10 revisions and the new settings page; the plugin's own .gitattributes (used by the published repository) keeps `lib/berkahsuite/` and the new page `-text`. The form flag `from_pgnsuite` keeps its name.
- Charter 1.2.

## [4.16.4-rc2] — 2026-12-15

The suite's adoption of parime's security checks v1.15.1, and shared ConfigTab r9. Replaces rc1 for the VM.

- Every JumpServer request (`inc/jmsapi.class.php`, both call sites) is checked against GLPI's server-side
  URL allowlist (`GLPI_SERVERSIDE_URL_ALLOWLIST`, `Toolbox::isUrlSafe()`) before it is sent. The check uses
  the address without port, credentials or query, so a JumpServer behind a port keeps working with GLPI's
  default list. A refused address fails the request with "refused by GLPI_SERVERSIDE_URL_ALLOWLIST".
  Redirects stay off (`CURLOPT_FOLLOWLOCATION` now set explicitly).
- CSV export: the header line, not only the data lines, is neutralized against spreadsheet formulas
  (new `PluginIntegrasipamanExporter::neutralizeRow()`).
- `front/manual.php` calls `Session::checkLoginUser()` before its existing right check.
- Shared ConfigTab r9 (byte-identical to the suite's `shared/pgnsuite/`): the version-list fetch is subject to
  the same allowlist; the settings page requires a logged-in user; the settings sub-nav shows plugin names
  only (versions stay in each section's "Plugin version" box and in the Versions section).
- Tests: new `tests/jmsapi_allowlist_test.php`; `exporter_test.php` covers `neutralizeRow()`; hash pins
  updated to r9.

## [4.16.4-rc1] — 2026-12-15

Shared suite code r8 only (byte-identical to the suite's `shared/pgnsuite/`). No other change.

- New `lib/pgnsuite/load.php`: `setup.php` loads ConfigTab, Menu and AssetTab through it instead of
  `class_exists()` + `require_once`. It loads the copy with the highest revision among the **active** suite
  plugins, so an old copy in the plugin GLPI happens to load first no longer hides newer ones. Any problem
  falls back to this plugin's own copy. Why this plugin first: it loads first on production, so its loader
  decides for the whole suite.
- ConfigTab r8: the Versions section says which copy of each shared class is running
  ("Running: ConfigTab r8 from …"). Menu r3 and AssetTab r3 only gain the revision marker in their header.
- Tests pin the new hashes and check that `setup.php` uses the loader.

## [4.16.3-rc1] — 2026-12-14

Shared ConfigTab r7 only (suite commit f871b21, byte-identical to `shared/pgnsuite/ConfigTab.php`). No other change.

- The suite settings page (ICT Tools under Setup) opens each plugin's section with a **Plugin version** box:
  installed version, latest release, status (Up to date, Update available, Newer than the latest release) and last
  check. The Versions section gets the same two columns. The latest releases come from the public suite manifest
  `teguh-umar/pgn-glpi-suite-versions`, read at most every 12 hours when an admin opens the page; a switch in the
  General section turns the check off.
- Why this plugin first: GLPI loads active plugins in installation order and the first suite plugin loaded supplies
  the shared class. On production that is integrasipaman, so its r5 copy hid the r6/r7 additions for every plugin.
- `tests/menu_test.php` pins the r7 hash.

## [4.16.2] — 2026-12-06

Final of `4.16.2-rc1` (version only), verified on staging (GLPI 11.0.13): upgrade from 4.16.1 with seeded tables,
49 pages load without a problem and no new PHP error; uninstall leaves no plugin table, automatic action or right,
and reinstall brings them back. No change on screen. It contains:

- `front/commandgroups.php` encodes its JSON replies with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS |
  JSON_HEX_QUOT`, and `front/session.php` escapes the sharing status badge class (rc1, found by the suite CI).

## [4.16.2-rc1] — 2026-12-05

Found by the new suite CI (GitHub Actions on the mirror, Semgrep job). No change on screen or in behaviour.

### Security

- `front/commandgroups.php` (the "Import from JumpServer" endpoint on Setup > Risk Rules) encodes its JSON replies
  with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`, so they hold no raw `<`, `>`, `&` or quotes.
  The reply was already sent as `application/json` and was not exploitable; this is defence in depth, as the
  lines come from JumpServer command groups and the request's `names` parameter. The browser's JSON parser reads
  the same values.
- `front/session.php`, Sharing tab: the status badge's CSS class is escaped with `htmlescape()`. It only ever
  comes from a fixed list of three classes; the escaping costs nothing and lets the scanner see it.
- Test guards for both (`commandgroups_test.php`, `sessionsharing_test.php`).
## [4.16.1] — 2026-12-04

Final of `4.16.1-rc2` (version only), verified on staging (GLPI 11.0.13, PHP 8.4, MySQL 8.0) with an uninstall
and reinstall: after uninstall no plugin table, automatic action, display preference, configuration row or
right is left; after reinstall everything is back and 49 pages load without a problem. It contains:

- Uninstall removes everything the plugin owns, as CHARTER §7 requires (rc1). **Back up the
  `glpi_plugin_jumpserver_*` tables before an uninstall to keep the pulled history.**
- Automatic actions are unregistered by plugin name (rc2).
- A real host name in a comment and two tests is replaced by a fictitious one (rc2).
## [4.16.1-rc2] — 2026-12-04

### Fixed

- Correction to rc1: uninstall did **not** leave the automatic actions behind. GLPI core's `Plugin::uninstall()`
  already calls `CronTask::Unregister('integrasipaman')`, which matches every `PluginIntegrasipaman*` cron
  class (checked against GLPI 11.0.13 and on staging). The plugin's own calls passed class names and matched
  nothing, but core cleaned up anyway. rc1's direct delete is replaced by the same core call with the plugin
  name, so the hook is complete on its own.
- A real JumpServer host name in a code comment and two tests is replaced by a fictitious one.
## [4.16.1-rc1] — 2026-12-04

### Changed

- Uninstall now removes everything the plugin owns, as CHARTER §7 requires: all 19 tables, the rights, the
  automatic actions with their logs, the list column preferences and both configuration contexts. Until 4.16.0
  it kept 18 tables of pulled history (only the connections, which hold credentials, were dropped), so that
  a reinstall would not lose history JumpServer had already rotated out. The owner chose the CHARTER
  (2026-12-04). **Back up the `glpi_plugin_jumpserver_*` tables before an uninstall to keep that history.**

### Fixed

- Uninstall left the automatic actions in place. `CronTask::Unregister()` matches by plugin name, and it was
  given class names, so it matched nothing; the weekly `entitlement_pull` was not even listed. They are now
  deleted by itemtype, with their logs.
- Uninstall left the list column preferences of the plugin's lists (User access, Session) in
  `glpi_displaypreferences`.
## [4.16.0] — 2026-12-04

Final of `4.16.0-rc7` (version only), verified in production (GLPI 11.0.13): with the Risk Rules toggle on,
Setup saves without a firewall block, the lists read back exactly, and Import then Save works. It contains
everything since 4.15.4, listed under the release candidates below:

- No seeded admin users or production prefixes (4.15.5-rc1).
- The list pages work on GLPI 11.0.13 again (4.15.6-rc1).
- A staging class, and ranges from Tools > IP Addressing on Correlation (rc1, rc2).
- The Risk Rules fallback by IP Addressing range (rc3).
- Import of command categories from JumpServer command groups (rc4).
- `reeval.php` opened by GET returns to Setup (rc5).
- The JumpServer address is posted in three parts (rc6).
- The Risk Rules lists are posted hex-encoded, so the production firewall does not block Save (rc7). This is a
  documented exception to CHARTER §5, recorded in the README's security notes.
## [4.16.0-rc7] — 2026-12-04

### Fixed

- Saving Setup was still blocked by the production firewall (Attack ID 20000008) whenever the connection kept
  its own rules on the Risk Rules tab. Only then are those lists posted (inherited lists are disabled and not
  sent), and they hold shell commands: `rm -rf`, `dd if=`, `net user`, `del /f`, and the imported command
  groups. The user found it by switching the toggle; the Correlation toggle was never blocked.
- The Risk Rules text boxes are now posted hex-encoded (`<name>__hex`). The raw text never leaves the browser,
  and the server decodes it back before saving. Only the seven Risk Rules fields are decoded, so the encoding
  cannot set any other field. A list that arrives broken saves nothing and shows an error. A page restored with
  Back gets its text boxes back.
## [4.16.0-rc6] — 2026-12-04

### Fixed

- Saving Setup in production was blocked by the web application firewall ("Web Page Blocked", Attack ID
  20000008). The form posted the JumpServer address as a full URL (`https://…`) in `jumpserver_url`, which the
  firewall reads as a remote file inclusion. The address is now typed in three parts: protocol (`https` /
  `http`), host name or IP address with an optional path, and port. The server rebuilds and checks the URL.
  - A saved address is pre-filled into the three fields. A pasted `https://host` moves its protocol to the
    list before Save.
  - `jumpserver_url` is still accepted from a page rendered before this release.
  - Same fix as githubrepos 0.1.1-rc2 and dockerinventory #143.
## [4.16.0-rc5] — 2026-12-03

### Fixed

- Opening `front/reeval.php` without the "Re-evaluate now" button ended on GLPI 11's BadRequest error page
  (`Html::displayErrorAndDie()` throws `BadRequestHttpException`). This happened on a reload of the result page,
  a bookmark, or the login redirect after an expired session replaying the URL. It now goes back to Setup with
  a note, and still runs nothing. Seen on the VM (GLPI 11.0.13).
## [4.16.0-rc4] — 2026-12-03

### Added

- Setup > Risk Rules > Command categories has an "Import from JumpServer command groups" button. It reads the
  connection's ACL command groups (`/api/v1/acls/command-groups/`) and adds one line per group,
  `Name: command1, command2`, below the existing lines.
  - Nothing is stored until the form is saved. The list on the Setup page stays the only source the evaluator
    reads, and nothing syncs in the background.
  - These are skipped and reported: regex groups (categories match plain text), groups with no command, and names
    already in the list (case ignored). A command that holds a comma is left out and counted. A colon in a name
    becomes " -", and names are cut to 32 characters.
  - The button appears only for a saved connection, to someone with the config update right. The endpoint
    serves only connections in the admin's entities.
## [4.16.0-rc3] — 2026-12-03

### Added

- Setup > Risk Rules: three fallback pickers by Tools > IP Addressing range (production, staging, development),
  separate from the Correlation pickers (user's choice). They are tested against the IP in the asset's JumpServer
  name, like the prefixes, in every match mode. An asset the Correlation ranges miss (for example a Computer found
  by name whose GLPI IP is elsewhere) can still be classified this way.
  - Order: GLPI production evidence, then the production prefixes and production fallback ranges, then the
    Correlation staging and development ranges, then the staging fallback range, then the development prefixes
    and development fallback ranges, then the STG/STAG name.
  - Staging and development score LOW, as before.

### Changed

- With IP Addressing active, an empty fallback prefix box is hidden. A box that still holds prefixes stays visible
  and keeps working until it is cleared.
- Picking no range leaves the rules hash unchanged, so the upgrade re-evaluates nothing. Picking a range, or
  editing a picked range in IP Addressing, re-evaluates the history.
## [4.16.0-rc2] — 2026-12-03

### Changed

- Setup > Correlation shows one production picker. With the IP Addressing plugin active, "Production
  networks (core IPNetwork)" is hidden. "Production IP ranges (Tools > IP Addressing)" replaces it. It stays
  visible while it still holds networks, so they can be cleared, and when IP Addressing is not active.
  Saved networks keep working.
## [4.16.0-rc1] — 2026-12-03

### Added

- Staging and development IP ranges from **Tools > IP Addressing**. Setup > Asset correlation now has
  three range pickers (production, staging, development). Each lists the ranges by name with their
  begin and end address, so the classification follows the names kept in GLPI instead of typed
  prefixes. Per connection, like the production ranges.
- A fourth asset class, **staging**. A high-risk command on a staging asset is LOW, note
  "Aset Staging". The asset mapping form offers it as a manual choice.

### Changed

- Order in which an asset is classified: production (IP network, production range, then production
  prefix), staging range, development range, development prefix, then the STG/STAG name. Production
  evidence always wins; a range picked for two classes counts as the higher one.
- An asset named with STG/STAG and no other evidence is now "staging" (was "development"). Both score
  LOW, so no risk priority changes.

### Upgrade

- No schema change (sset_class is VARCHAR(20)). Includes 4.15.6-rc1. Run in/console cache:clear,
  pick the staging and development ranges in Setup, then run the correlation (or wait for the cron) so
  existing assets are classified again. With no staging or development range picked, results are the
  same as 4.15.6 except STG/STAG names, which now show "staging".
## [4.15.6-rc1] — 2026-12-03

### Fixed

- GLPI 11.0.13: every list page (User access by user and by group, Log Session, the asset, user, node
  and platform mappings) failed with "DbUtils::getClassForItemtype(): Argument #1 ($itemtype) must be
  of type string, null given". These itemtypes keep their `glpi_plugin_jumpserver_*` tables, and
  11.0.13 no longer maps such a table back to its class by itself. The plugin now registers the
  mapping when it starts. Works on 11.0.5 as before.

### Upgrade

- No schema change. Includes the 4.15.5-rc1 changes. Run `bin/console cache:clear` after the upgrade.

## [4.15.5-rc1] — 2026-11-23

### Changed

- No seeded defaults with real data: the fallback admin-user list and the production IP prefixes now start
  empty on a new install. Each site enters its own values in the risk settings (per connection or the
  saved default). An existing install keeps the values already saved in its configuration.
- Plugin author shown in GLPI: Teguh DHAMAR.
- Repository governance files (CHARTER, AGENTS, CITATION, NOTICE, SECURITY, LICENSE); docs, comments
  and test data use invented names and addresses only.

### Upgrade

- No schema change. Log out and in again after the upgrade.

## [4.15.4] — 2026-11-16

### Fixed
- **The GRC & Compliance dashboard (and any page that builds the dashboard card list) no longer dies with *getCardTypes(): Argument #1 ($cards) must be of type array, null given*.** GLPI calls the `dashboard_cards` hook with no argument, so the callback receives null; the strict `array` type turned that into a fatal. `getCardTypes()` now accepts null and treats it as an empty list. Present in 4.15.2 and 4.15.3 on every page that lists dashboard cards. Found by the grcbridge session on staging 2; confirmed by the orchestrator.

## [4.15.3] — 2026-11-15

### Fixed
- **Fresh install no longer stops half-way.** On an empty database, `plugin:install` reached the v4.5.1 back-fill (`joins_backfilled`) before the connection column existed on the logs table and failed with *Unknown column 'l.plugin_jumpserver_connections_id'*, leaving half the tables. The back-fill now also requires that column. An upgrade (production) is not affected: the column has been there since 4.0.0. Found by the grcbridge session on a fresh staging install. Verified on the VM as `4.15.3-rc1`: production upgrade clean, staging fresh install complete, session-pull cron run completed.

## [4.15.2] — 2026-11-11

### Changed
- **README brought up to date.** It said 4.11.1 and pointed at an old 3.4.2 manual. It now names the current version and the in-plugin Manual (`docs/manual.md`, 4.15.0), and describes the shared-session notes and the `JoinedBy` / `SharedBy` columns (4.12.0, 4.13.0), the provisioning existence check, OS-family platforms and "needs mapping" (4.13.1, 4.14.0), and the Manual page (4.15.0). No code change.

## [4.15.1] — 2026-11-10

### Changed
- **Manual updated to 4.15.0.** `docs/manual.md` is copied again from the suite's `docs/manual/integrasipaman.md`, which Copilot brought from 4.5.0 to 4.15.0. The scrubbed text names no hosts, IPs or people. Final: the §4.6 row "Platforms by OS family" had 4 cells in a 3-column table, so its explanation was dropped; fixed at the source and copied again.
- **Lag warning ignores the patch level.** The Manual page warns only when the manual documents an older minor release (4.15.0 is current for any 4.15.x). The version line is also read when it is bold (`**4.15.0**`), as the new header writes it.

## [4.15.0] — 2026-11-09

### Added
- **User manual inside the plugin** (suite rule, 2026-11-09). A **Manual** entry in the plugin menu and a **Manual** button on the Setup page open `front/manual.php`. It renders `docs/manual.md` (copied at build from the suite's `docs/manual/integrasipaman.md`) with GLPI's league/commonmark, with raw HTML escaped and unsafe links dropped. The page shows the manual's version and warns when it documents an older release than the one installed. A missing file shows a notice.

## [4.14.0] — 2026-11-09

### Added
- **Platform by OS family.** New per-connection setting in Setup > Asset provisioning: one line per platform, `Platform: keyword, keyword`. When an OS has no exact platform mapping, the first line with a keyword the OS name contains (case-insensitive) decides, and the platform is looked up by name in PAMAN. The exact mapping still wins; a rule naming a platform PAMAN does not have refuses the Send with that reason. Default: `Linux: linux, ubuntu, debian, centos, red hat, rocky, alma, openeuler, oracle` and `Windows: windows`. Kubernetes/SKE are left out on purpose: in PAMAN they are Cloud assets, and provisioning only creates Hosts.

- **Map first, then send.** An Eligible Computer whose node or platform cannot be resolved reads `Eligible - needs mapping` on its tab and in the queue; its Send is disabled and both places link to the Node and Platform mapping pages. Display only: the stored status does not change.
- **The Node and Platform mapping pages have an Add button.** GLPI draws its `+ Add` from the menu entry, and these pages sit under Asset provisioning, which declares none; no page linked to the add forms, so a mapping could not be created from the UI.

### Fixed
- **The queue and Send also know an asset is already in PAMAN.** An Eligible row made before 4.13.1 stayed in the queue with a live checkbox until the next scan, although its tab already said "already in PAMAN". The queue now shows it as `Already in PAMAN` with no checkbox, and a first Send of a host PAMAN already holds is refused before any mapping or network step. It used to adopt the host and PATCH node/platform onto it.
- **The OS is read from `glpi_items_operatingsystems`.** The plugin read `operatingsystems_id` off the Computer, a column GLPI no longer has, so the per-OS platform mapping never matched and the message read `OS is not mapped` with no name. A Computer with no OS now says so. A provisioned row whose platform now resolves differently from what was sent turns Drift.

## [4.13.1] — 2026-11-07

### Fixed
- **Provisioning no longer offers Send for an asset that already exists in PAMAN.** The queue only knew about hosts this plugin had sent itself, so a host created in PAMAN by hand showed as Eligible with a Send button. Existence is now decided by identity (address, or name, case-insensitive) against the host list `entitlement_pull` already stores for the connection, independent of the type/OS mapping. Such a Computer is not queued, an unsent Eligible row is dropped on the next refresh, and the tab says the asset is already present.

## [4.13.0] — 2026-11-04

A HIGH row (non-admin, production, high-risk) now says how the user reached production. Under the access policy, a
non-admin reaches production only by joining a session someone else shared.

### Changed
- **Catatan of a HIGH row** is one of two notes, and both texts can be set per connection in Command risk evaluation.
  "Butuh Tindak Lanjut" is no longer produced.
  - **`Shared session`**: the command was typed by someone joined to *another user's* shared session, while the
    join was live.
  - **`Akses Langsung Non-Admin`**: every other HIGH row, including the session owner's own commands. This should
    not happen under the access policy. A row means a wrong grant, a user not known as an admin, or a join not
    pulled yet.
- Other notes do not change.

### Added
- New joins send the HIGH commands of their session back through evaluation, so a join pulled after its commands
  still takes effect.

### Notes
- Both notes are part of the rules hash. The upgrade re-evaluates every stored command once, in chunks, through the
  `evaluate_commands` cron.
- The evaluator reads every join, whoever triggers it. A manual re-evaluation by a sub-entity user cannot drop the
  note.

## [4.12.0] — 2026-11-04

Non-admins reach production only by joining a session someone else shared. JumpServer files each command under
whoever **typed** it (VM-checked: in Alice Example's session, the commands of Bob Example read
`Bob Example(bob.example)`), so the command row never said that the session was someone else's. This release
lays the session-join records over the commands to show both who was joined and who shared the session.

### Added
- **High-risk detail: `JoinedBy` column** (the last column, so saved hidden-column choices keep their place).
  It names who was joined to the shared session when each command ran. It is also included in the CSV, Excel and
  Print exports.
- **High-risk detail: `SharedBy` column** (after `JoinedBy`). It shows the owner of a shared session, who gave
  the share. It is empty for sessions nobody joined.
- **High-risk detail: "Sessions that were shared" filter.** It keeps every command of a session someone joined,
  including commands run before and after the join.
- **Session Sharing > Who joined: `High-risk` column.** It shows the number of high-risk commands run in the
  session while the join lasted. The number links to High-risk detail, filtered to that session. The Who joined
  CSV gains a `High-risk commands` column.

### Changed
- **Schema:** `glpi_plugin_jumpserver_logs.session_jms_id` (indexed) is added and backfilled from the stored
  JSON during the upgrade. The cron fills it for new share and join rows.

### Notes
- Refused joins never count as present.
- A join with no `date_left` ends at the session's `date_end`. Production had no finished join without a
  `date_left` (checked 2026-11-04).
- Times are compared on one clock: join times carry their own offset and are converted into GLPI's timezone,
  so the JumpServer server offset does not matter.

## [4.11.1] — 2026-11-03

A patch release on 4.11.0, with no schema change. It was verified on the production VM before release.

### Verification

Upgraded from 4.11.0, then ran `entitlement_pull`:
- Map rows pointing at a Computer id that no longer exists in GLPI went from 44 ids / 166 rows to 0 / 0.
- The rows that had been expected to remain belonged to an asset that a live Computer had been correlated to
  since the last measurement. That Computer now holds the same rows, so no access was lost.
- On the Asset sub-tab, the duplicates and the Groups card are gone.
- The Setup > Plugins wrench opens the suite settings.

### Fixed
- **Access is no longer counted twice on the Asset sub-tab.** When a Computer was deleted from GLPI and
  recreated, both its old id and its new id held rows for the same JumpServer asset.
  - After a successful refresh of a Computer, the cron now removes rows for that same asset when they belong
    to a Computer id that no longer exists in `glpi_computers`.
  - Not removed: a Computer in the trash, two live Computers that share an asset, or an asset with no live
    successor. That last one still reads "asset no longer in GLPI".

### Changed
- The Setup > Plugins wrench opens `front/pgnsuite.settings.php?section=integrasipaman`, like every other
  suite plugin. `front/config.form.php` still saves the form, and the Tools ICT menu entry still points at it.

### Removed
- The Groups card under the Asset sub-tab. The Group sub-tab has listed the same groups since 4.11.0. The only
  thing it does not repeat is the per-group "differs" badge; the member pop-up shows the actual members.

## [4.11.0] — 2026-11-02

A minor release. **Schema change:** four new tables and three new columns, created by `plugin:install --force`.
It was verified on the production VM: `entitlement_pull` takes about 7 minutes 15 seconds.

### Added
- **User access is three sub-tabs.** The menu entry lands on User.
  - **User**: one row per person. Columns: groups, assets, role, accounts, and number of assets. Group and
    asset chips open a pop-up with the full list.
  - **Group**: one row per group. Click the member count for the member list.
  - **Asset**: the previous per-Computer table, unchanged, with its CSV.

  User and Group are GLPI searches, with sorting, filters and export.
- New tables: `glpi_plugin_jumpserver_jmsusers`, `glpi_plugin_jumpserver_ruleassets`,
  `glpi_plugin_jumpserver_accessusers` and `glpi_plugin_jumpserver_accessgroups`.
- New columns: `protocols` on `permrules` and on `hosts`, and `comment` on `usergroups`.
- `front/groupmembers.php?id=<id>` returns one group's member list for the pop-up. It answers 403 for a
  group outside the viewer's entities.
- Until the first cron run after the upgrade, the User and Group sub-tabs say the report is not built yet,
  instead of showing an empty table.

### Changed
- `entitlement_pull` adds three steps to each run:
  - pull every JumpServer user with their system role;
  - ask which rules reach each JumpServer host;
  - rebuild the User and Group rows.

  A failure in one of these steps is logged and does not stop the run. The per-Computer refresh and the
  return value of the run are unchanged.
- Rule-to-host links are pruned only when the host list arrived complete. A failed later page no longer
  prunes them.
- Text from the server is cut to the column width before it is stored.
