<?php

/**
 * Berkah Suite for GLPI — shared settings page, one entry in the Setup sidebar (revision r10).
 *
 * r10 (rename to Berkah Suite for GLPI): namespace GlpiPlugin\Berkahsuite, hook
 * "berkahsuite_config_section", config context "berkahsuite", page
 * front/berkahsuite.settings.php, manifest repo berkah-suite-versions. During the
 * transition the old hook "pgnsuite_config_section" and the old page
 * front/pgnsuite.settings.php are accepted too (LEGACY_HOOK, LEGACY_PAGE_FILE), and
 * the Versions section reads a plugin's revision from either folder. The loader copies
 * the old settings once. Otherwise unchanged; CONTRACT_VERSION stays 1.
 * Its title is the customisable suite label (default "ICT Tools"), the same one the
 * Tools ICT menu uses, edited in this page's own "General" section.
 *
 * r9 (2026-12-15, suite adoption of parime's security checks v1.15.1): the manifest is
 * fetched only if GLPI's server-side URL allowlist (GLPI_SERVERSIDE_URL_ALLOWLIST) accepts
 * MANIFEST_URL, checked here and again inside callCurl(); a refused URL is reported as
 * the check error. front/pgnsuite.settings.php now calls Session::checkLoginUser() first.
 * The sub-nav shows plugin names only (user request): installed versions stay in each
 * section's "Plugin version" box and in the "Versions" section.
 * Otherwise unchanged; CONTRACT_VERSION stays 1.
 *
 * r8 (2026-12-15, user decision): ships with lib/pgnsuite/load.php, which loads this
 * class, Menu and AssetTab from the active suite plugin with the newest copy instead
 * of from whichever plugin GLPI loads first (design: docs/pgnsuite-r8-loader-design.md
 * in the suite). The Versions section says which copy of each class is running.
 * Otherwise unchanged; CONTRACT_VERSION stays 1.
 *
 * r7 (2026-12-10, user request): a "Plugin version" box at the top of every plugin's
 * section (installed version, latest release, status, last check), and the same two
 * columns in the "Versions" section. The latest releases come from ONE suite manifest
 * (MANIFEST_URL, a public versions.json kept by the orchestrator at every final
 * release), not from each plugin's repository: several suite repositories are private
 * or publish no GitHub release. The manifest is read at most every 12 hours, only when
 * an admin opens this page, with a short timeout and GLPI's own proxy settings. The
 * request is a plain HTTPS GET: nothing about this GLPI is sent. "Check for new
 * versions" (General section, on by default) turns it off for a server without
 * Internet access. Read-only otherwise; CONTRACT_VERSION stays 1.
 *
 * r6 (2026-12-09, user request): installed versions on this page, so an admin need not
 * open Setup > Plugins. Each plugin's entry in the sub-nav shows its installed version,
 * and a "Versions" section lists every suite plugin that registered a section, with
 * name, key, installed version and the ConfigTab revision its copy ships. Read-only;
 * the section hook and every public method are unchanged (CONTRACT_VERSION stays 1).
 *
 * r5 (2026-10-27, user decision): the settings moved OUT of Setup > General (they
 * were a tab there up to r4) into their own Setup entry. The section hook below is
 * unchanged, so a plugin's own settings code needs no change; it ships this file and
 * front/pgnsuite.settings.php (byte-identical, see shared/pgnsuite/front/).
 *
 * CANONICAL COPY: shared/berkahsuite/ConfigTab.php in the suite repository.
 * Every suite plugin ships this file byte-identical at lib/berkahsuite/ConfigTab.php.
 * Never edit a plugin's copy on its own — change the canonical copy, bump
 * CONTRACT_VERSION if the API changes, and redistribute to every plugin (hub §5).
 */

namespace GlpiPlugin\Berkahsuite;

use CommonGLPI;
use Config;
use Html;
use Plugin;
use Session;
use Toolbox;

final class ConfigTab extends CommonGLPI
{
    public const CONTRACT_VERSION = 1;

    /** Revision of this shared file (r10). Shown in the "Versions" section. */
    public const REVISION = 10;

    /** The suite's release manifest: {"schema":1,"plugins":{"<key>":{"version":"x.y.z"}}}. */
    public const MANIFEST_URL = 'https://raw.githubusercontent.com/teguh-umar/berkah-suite-versions/main/versions.json';

    /** Read the manifest at most this often (seconds), and retry a failed read after an hour. */
    private const CHECK_INTERVAL = 43200;
    private const RETRY_INTERVAL = 3600;

    /** Keys in the berkahsuite config context. version_check: '0' off, anything else on. */
    private const CHECK_KEY    = 'version_check';
    private const MANIFEST_KEY = 'version_manifest';
    private const CHECKED_KEY  = 'version_checked_at';
    private const ERROR_KEY    = 'version_check_error';

    public const HOOK = 'berkahsuite_config_section';

    /** Transition only: names before the rename. Removed in the cleanup release. */
    public const LEGACY_HOOK      = 'pgnsuite_config_section';
    public const LEGACY_PAGE_FILE = 'front/pgnsuite.settings.php';

    /** Same context, key and default as Menu and AssetTab (each reads it itself). */
    public const CONFIG_CONTEXT = 'berkahsuite';
    public const DEFAULT_LABEL  = 'ICT Tools';
    public const LABEL_MAX      = 40;

    /** Every plugin ships this controller; the menu points at the first one found. */
    public const PAGE_FILE = 'front/berkahsuite.settings.php';

    /** Core's Setup sector key. */
    private const SECTOR = 'config';

    private const SESSION_KEY = 'berkahsuite_active_section';

    /** Not valid plugin keys (those match /^[a-z0-9]+$/), so they never collide. */
    private const GENERAL  = '_general';
    private const VERSIONS = '_versions';

    /** Revision marker every copy carries in its header comment ("(revision rN)"). */
    private const REVISION_PATTERN = '/\(revision r(\d+)\)/';

    /**
     * Call from plugin_init_<plugin>(), as before (no argument: the r4 call sites stay).
     * Adds this class to the Setup sector for the calling plugin, read from the calling
     * setup.php's path because every plugin calls this before it sets its section hook,
     * and for every plugin that has registered a section so far. Repeated calls are
     * harmless: core keys the entry by class name, so the sidebar shows one entry.
     */
    public static function register(): void
    {
        global $PLUGIN_HOOKS;

        $plugins = array_keys(self::providers());
        $caller  = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['file'] ?? '';
        if (preg_match('#[\\\\/](?:plugins|marketplace)[\\\\/]([a-z0-9]+)[\\\\/]setup\.php$#', (string) $caller, $m)) {
            $plugins[] = $m[1];
        }

        foreach (array_unique($plugins) as $plugin) {
            if (!is_string($plugin) || !preg_match('/^[a-z0-9]+$/', $plugin)) {
                continue;
            }
            $current = $PLUGIN_HOOKS['menu_toadd'][$plugin][self::SECTOR] ?? [];
            $current = is_array($current) ? $current : [$current];
            if (!in_array(self::class, $current, true)) {
                $current[] = self::class;
            }
            $PLUGIN_HOOKS['menu_toadd'][$plugin][self::SECTOR] = $current;
        }
    }

    public static function label(): string
    {
        static $label = null;
        if ($label === null) {
            $value = Config::getConfigurationValues(self::CONFIG_CONTEXT, ['label'])['label'] ?? '';
            $label = is_string($value) && trim($value) !== '' ? trim($value) : self::DEFAULT_LABEL;
        }
        return $label;
    }

    public static function getTypeName($nb = 0)
    {
        return self::label();
    }

    public static function getIcon()
    {
        return 'ti ti-adjustments-alt';
    }

    /**
     * One entry under Setup. Hidden for a user who may see no section, and while no
     * active plugin ships the page controller (e.g. mid-rollout).
     *
     * @return array|false
     */
    public static function getMenuContent()
    {
        $page = self::pagePath();
        if ($page === null || self::allSections() === []) {
            return false;
        }
        return [
            'title' => self::label(),
            'page'  => $page,
            'icon'  => self::getIcon(),
        ];
    }

    /**
     * The settings page itself. Called by every plugin's front/berkahsuite.settings.php.
     */
    public static function displayPage(): void
    {
        $sections = self::allSections();
        if ($sections === []) {
            Html::displayRightError();
            return;
        }
        Html::header(self::label(), '', self::SECTOR, strtolower(self::class));
        self::renderSections($sections);
        Html::footer();
    }

    /**
     * URL a plugin's config controller redirects to after saving, landing back
     * on this page with the plugin's own section selected.
     */
    public static function getReturnUrl(string $section): string
    {
        $_SESSION[self::SESSION_KEY] = $section;
        $page = self::pagePath();
        return $page !== null ? Html::getPrefixedUrl($page) : Config::getFormURL();
    }

    /**
     * The suite's own "General" section: the label form. Posts to core
     * config.form.php with config_context, which saves through configUpdate() below.
     */
    public static function renderGeneral(): void
    {
        $stored = Config::getConfigurationValues(self::CONFIG_CONTEXT, ['label'])['label'] ?? '';

        echo '<form method="post" action="' . htmlescape(Config::getFormURL()) . '">';
        echo '<div class="card"><div class="card-body">';
        echo '<div class="mb-3" style="max-width:32rem">';
        echo '<label class="form-label" for="berkahsuite-label">' . htmlescape(__('Name')) . '</label>';
        echo sprintf(
            '<input type="text" class="form-control" id="berkahsuite-label" name="label" value="%s" maxlength="%d" placeholder="%s">',
            htmlescape(is_string($stored) ? $stored : ''),
            self::LABEL_MAX,
            htmlescape(self::DEFAULT_LABEL)
        );
        echo '<div class="form-text">'
            . htmlescape(sprintf(
                'Shown as the sidebar menu, this settings page under Setup and the asset tab. '
                . 'Leave empty for "%s". Other users see a new name after they log in again.',
                self::DEFAULT_LABEL
            ))
            . '</div>';
        echo '</div>';
        echo '<div class="mb-3">';
        echo Html::hidden(self::CHECK_KEY, ['value' => '0']);
        echo '<label class="form-check form-switch">';
        echo sprintf(
            '<input type="checkbox" class="form-check-input" name="%s" value="1"%s>',
            self::CHECK_KEY,
            self::checkEnabled() ? ' checked' : ''
        );
        echo '<span class="form-check-label">' . htmlescape('Check for new versions') . '</span>';
        echo '</label>';
        echo '<div class="form-text">'
            . htmlescape(
                'Reads the suite\'s list of released versions on GitHub at most every 12 hours, '
                . 'when an admin opens this page. Nothing about this GLPI is sent. Turn it off '
                . 'on a server without Internet access.'
            )
            . '</div>';
        echo '</div>';
        echo Html::hidden('config_context', ['value' => self::CONFIG_CONTEXT]);
        echo Html::hidden('config_class', ['value' => self::class]);
        echo Html::submit(_sx('button', 'Save'), ['name' => 'update', 'class' => 'btn btn-primary']);
        echo '</div></div>';
        Html::closeForm();
    }

    /**
     * Called by core Config::prepareInputForUpdate() (config_class). Its return value
     * is exactly what gets stored, so only "label" and "version_check" can be written
     * through this form.
     * core config.form.php checks only config READ, so UPDATE is enforced here.
     * Core redirects back to the referer, which is this settings page.
     */
    public static function configUpdate(array $input): array
    {
        if (!Session::haveRight('config', UPDATE)) {
            return [];
        }
        $label = preg_replace('/[\p{C}]+/u', '', (string) ($input['label'] ?? ''));
        $label = trim(preg_replace('/\s+/u', ' ', (string) $label) ?? '');
        $label = mb_substr($label, 0, self::LABEL_MAX);

        // The sidebar is cached per session: rebuild it for this admin now.
        unset($_SESSION['glpimenu']);
        $_SESSION[self::SESSION_KEY] = self::GENERAL;

        return [
            'label'         => $label,
            self::CHECK_KEY => ($input[self::CHECK_KEY] ?? '0') === '1' ? '1' : '0',
        ];
    }

    /**
     * "/plugins/<key>/front/berkahsuite.settings.php" of the first active plugin that
     * ships the controller, in the order plugins registered their sections.
     */
    private static function pagePath(): ?string
    {
        static $page = false;
        if ($page !== false) {
            return $page;
        }
        foreach ([self::PAGE_FILE, self::LEGACY_PAGE_FILE] as $file) {
            foreach (array_keys(self::providers()) as $plugin) {
                if (!is_string($plugin) || !preg_match('/^[a-z0-9]+$/', $plugin) || !Plugin::isPluginActive($plugin)) {
                    continue;
                }
                $dir = Plugin::getPhpDir($plugin);
                if (is_string($dir) && is_file($dir . '/' . $file)) {
                    return $page = '/plugins/' . $plugin . '/' . $file;
                }
            }
        }
        return $page = null;
    }

    /**
     * @param array<string, array{title: string, icon: string, order: int, render: string}> $sections
     */
    private static function renderSections(array $sections): void
    {
        $requested = $_GET['section'] ?? null;
        $active    = is_string($requested) ? $requested : ($_SESSION[self::SESSION_KEY] ?? null);
        unset($_SESSION[self::SESSION_KEY]);
        if (!isset($sections[$active])) {
            $active = array_key_first($sections);
        }

        // Not .nav-pills: its primary-tinted active state (#FEC95C on the default palette)
        // is unreadable. Core's --glpi-tabs-* variables match GLPI's own vertical tabs in
        // every palette; the active marker uses the active text color, which each
        // palette pairs with its active background.
        echo '<style>'
            . '.berkahsuite-subnav .nav-link{background:var(--glpi-tabs-bg);color:var(--glpi-tabs-fg);'
            . 'border:1px solid var(--glpi-tabs-border-color);border-left:5px solid transparent;'
            . 'border-radius:0;margin-bottom:-1px;text-align:left}'
            . '.berkahsuite-subnav .nav-link:hover{color:var(--glpi-tabs-active-fg)}'
            . '.berkahsuite-subnav .nav-link.active{background:var(--glpi-tabs-active-bg);'
            . 'color:var(--glpi-tabs-active-fg);border-left-color:var(--glpi-tabs-active-fg);font-weight:bold}'
            // The sub-nav is as wide as its longest title (capped), not a quarter of the page.
            . '.berkahsuite-config-nav{flex:0 0 auto}'
            . '.berkahsuite-config-nav .nav-link{white-space:nowrap}'
            . '@media (min-width:768px){.berkahsuite-config-nav{width:max-content;max-width:16rem}'
            . '.berkahsuite-config-nav .nav-link{overflow:hidden;text-overflow:ellipsis}}'
            . '.berkahsuite-config-body{flex:1 1 auto;min-width:0}'
            . '</style>';
        echo '<div class="d-flex flex-column flex-md-row gap-3 berkahsuite-config">';
        echo '<div class="berkahsuite-config-nav"><div class="nav flex-column berkahsuite-subnav" role="tablist">';
        $installed = self::installedPlugins(array_keys($sections));
        foreach ($sections as $key => $section) {
            $is_active = $key === $active;
            echo sprintf(
                '<button type="button" class="nav-link%s" data-bs-toggle="pill" data-bs-target="#berkahsuite-%s" role="tab" aria-selected="%s" title="%s"><i class="%s me-2"></i>%s</button>',
                $is_active ? ' active' : '',
                htmlescape($key),
                $is_active ? 'true' : 'false',
                htmlescape($section['title']),
                htmlescape($section['icon']),
                htmlescape($section['title'])
            );
        }
        echo '</div></div>';

        echo '<div class="berkahsuite-config-body"><div class="tab-content">';
        $latest = self::latestVersions();
        foreach ($sections as $key => $section) {
            echo sprintf(
                '<div class="tab-pane fade%s" id="berkahsuite-%s" role="tabpanel">',
                $key === $active ? ' show active' : '',
                htmlescape($key)
            );
            if (isset($installed[$key])) {
                self::renderVersionBox($installed[$key]['version'], $latest['plugins'][$key] ?? null, $latest);
            }
            call_user_func($section['render']);
            echo '</div>';
        }
        echo '</div></div></div>';
    }

    private static function canEditLabel(): bool
    {
        return Session::haveRight('config', UPDATE);
    }

    /**
     * The suite's "Versions" section: every active suite plugin that registered a section
     * (whether or not this user may see it), its installed version as in Setup > Plugins,
     * and the ConfigTab revision its own copy ships. Read-only.
     */
    public static function renderVersions(): void
    {
        $keys = self::registeredPlugins();
        $installed = self::installedPlugins($keys);
        uasort(
            $installed,
            static fn(array $a, array $b): int => strcasecmp($a['name'], $b['name'])
        );

        $latest = self::latestVersions();

        echo '<div class="card"><div class="card-body">';
        echo '<table class="table table-sm table-hover mb-2"><thead><tr>'
            . '<th>' . htmlescape(__('Plugin')) . '</th>'
            . '<th>' . htmlescape(__('Directory')) . '</th>'
            . '<th>' . htmlescape(__('Version')) . '</th>'
            . '<th>' . htmlescape('Latest release') . '</th>'
            . '<th>' . htmlescape(__('Status')) . '</th>'
            . '<th>ConfigTab</th>'
            . '</tr></thead><tbody>';
        foreach ($installed as $key => $plugin) {
            $revision = self::copyRevision($key);
            $release  = $latest['plugins'][$key] ?? null;
            echo '<tr>'
                . '<td>' . htmlescape($plugin['name']) . '</td>'
                . '<td><code>' . htmlescape($key) . '</code></td>'
                . '<td>' . htmlescape($plugin['version']) . '</td>'
                . '<td>' . htmlescape($release ?? '—') . '</td>'
                . '<td>' . self::statusBadge(self::versionStatus($plugin['version'], $release, $latest)) . '</td>'
                . '<td>' . htmlescape($revision !== null ? 'r' . $revision : '≤ r4') . '</td>'
                . '</tr>';
        }
        echo '</tbody></table>';
        echo '<div class="form-text mb-1">' . htmlescape(self::checkSummary($latest)) . '</div>';
        echo '<div class="form-text mb-1">'
            . htmlescape(
                'Installed versions, as in Setup > Plugins. '
                . 'A plugin with an older copy gets the current one in its next release.'
            )
            . '</div>';
        echo '<div class="form-text">' . htmlescape(self::loadedSummary()) . '</div>';
        echo '</div></div>';
    }

    /**
     * Which copy of each shared class runs in this request, as lib/berkahsuite/load.php
     * recorded it, e.g. "Running: ConfigTab r8 from integrasipaman · Menu r3 from …".
     */
    private static function loadedSummary(): string
    {
        $choices = function_exists(__NAMESPACE__ . '\\loaded') ? loaded() : [];
        $parts = [];
        foreach (['ConfigTab', 'Menu', 'AssetTab'] as $class) {
            $choice = $choices[$class] ?? null;
            if (is_array($choice) && isset($choice['key'])) {
                $parts[] = sprintf(
                    '%s %s from %s',
                    $class,
                    isset($choice['revision']) ? 'r' . (int) $choice['revision'] : '(own copy, after an error)',
                    (string) $choice['key']
                );
            } elseif (class_exists(__NAMESPACE__ . '\\' . $class, false)) {
                $parts[] = $class === 'ConfigTab'
                    ? sprintf('ConfigTab r%d loaded by a plugin without the r8 loader', self::REVISION)
                    : $class . ' loaded by a plugin without the r8 loader';
            }
        }
        return 'Running: ' . implode(' · ', $parts) . '.';
    }

    /**
     * Active plugins that registered a section, in registration order.
     *
     * @return list<string>
     */
    private static function registeredPlugins(): array
    {
        $keys = [];
        foreach (array_keys(self::providers()) as $plugin) {
            if (is_string($plugin) && preg_match('/^[a-z0-9]+$/', $plugin) && Plugin::isPluginActive($plugin)) {
                $keys[] = $plugin;
            }
        }
        return $keys;
    }

    /**
     * Name and installed version (glpi_plugins) per plugin key, one query per request.
     *
     * @param list<string> $keys
     * @return array<string, array{name: string, version: string}>
     */
    private static function installedPlugins(array $keys): array
    {
        global $DB;

        static $cache = [];
        $missing = array_values(array_diff(
            array_filter($keys, static fn($k): bool => is_string($k) && preg_match('/^[a-z0-9]+$/', $k) === 1),
            array_keys($cache)
        ));
        if ($missing !== []) {
            foreach ($missing as $key) {
                $cache[$key] = null;
            }
            foreach ($DB->request([
                'SELECT' => ['directory', 'name', 'version'],
                'FROM'   => Plugin::getTable(),
                'WHERE'  => ['directory' => $missing],
            ]) as $row) {
                $cache[(string) $row['directory']] = [
                    'name'    => (string) $row['name'],
                    'version' => (string) $row['version'],
                ];
            }
        }

        $out = [];
        foreach ($keys as $key) {
            if (is_string($key) && isset($cache[$key])) {
                $out[$key] = $cache[$key];
            }
        }
        return $out;
    }

    /**
     * The "Plugin version" box at the top of a plugin's section.
     *
     * @param array{enabled: bool, plugins: array<string, string>, checked_at: string, error: string} $latest
     */
    private static function renderVersionBox(string $installed, ?string $release, array $latest): void
    {
        echo '<div class="card mb-3"><div class="card-body py-2 d-flex align-items-start gap-3">';
        echo '<i class="ti ti-package fs-2 mt-1" aria-hidden="true"></i><div>';
        echo '<div class="fw-bold mb-1">' . htmlescape('Plugin version') . '</div>';
        echo '<div class="d-flex flex-wrap align-items-center gap-2">';
        echo '<span>' . htmlescape('Installed version') . '</span>'
            . '<span class="badge bg-blue-lt">' . htmlescape($installed !== '' ? $installed : '—') . '</span>';
        echo '<span class="ms-2">' . htmlescape('Latest release') . '</span>'
            . '<span class="badge bg-secondary-lt">' . htmlescape($release ?? '—') . '</span>';
        echo self::statusBadge(self::versionStatus($installed, $release, $latest));
        echo '</div>';
        echo '<div class="form-text mt-1"><i class="ti ti-clock me-1" aria-hidden="true"></i>'
            . htmlescape(self::checkSummary($latest)) . '</div>';
        echo '</div></div></div>';
    }

    /**
     * uptodate | update (a newer release exists) | ahead (installed is newer, e.g. a
     * release candidate) | unknown (no manifest entry) | off (checking is turned off).
     *
     * @param array{enabled: bool, plugins: array<string, string>, checked_at: string, error: string} $latest
     */
    private static function versionStatus(string $installed, ?string $release, array $latest): string
    {
        if (!$latest['enabled']) {
            return 'off';
        }
        if ($release === null || $installed === '') {
            return 'unknown';
        }
        $cmp = version_compare(self::normalizeVersion($installed), self::normalizeVersion($release));
        return $cmp === 0 ? 'uptodate' : ($cmp < 0 ? 'update' : 'ahead');
    }

    /** "v1.2.3" and "1.2.3" compare equal; PHP's version_compare orders "-rcN" before the final. */
    private static function normalizeVersion(string $version): string
    {
        return ltrim(trim($version), 'vV');
    }

    private static function statusBadge(string $status): string
    {
        [$class, $icon, $label] = match ($status) {
            'uptodate' => ['bg-green-lt', 'ti-circle-check', 'Up to date'],
            'update'   => ['bg-orange-lt', 'ti-arrow-up-circle', 'Update available'],
            'ahead'    => ['bg-azure-lt', 'ti-flask', 'Newer than the latest release'],
            'off'      => ['bg-secondary-lt', 'ti-circle-off', 'Not checked'],
            default    => ['bg-secondary-lt', 'ti-help-circle', 'Unknown'],
        };
        return sprintf(
            '<span class="badge %s"><i class="ti %s me-1" aria-hidden="true"></i>%s</span>',
            $class,
            $icon,
            htmlescape($label)
        );
    }

    /**
     * @param array{enabled: bool, plugins: array<string, string>, checked_at: string, error: string} $latest
     */
    private static function checkSummary(array $latest): string
    {
        if (!$latest['enabled']) {
            return 'Checking for new versions is turned off (General section).';
        }
        $when = $latest['checked_at'] !== ''
            ? sprintf('Last checked: %s', Html::convDateTime($latest['checked_at']))
            : 'Not checked yet';
        if ($latest['error'] !== '') {
            return sprintf('%s. The last check failed (%s); it is retried within an hour.', $when, $latest['error']);
        }
        return $when . ' (checked again every 12 hours).';
    }

    private static function checkEnabled(): bool
    {
        $value = Config::getConfigurationValues(self::CONFIG_CONTEXT, [self::CHECK_KEY])[self::CHECK_KEY] ?? '1';
        return (string) $value !== '0';
    }

    /**
     * The latest released version per plugin key, from the cached manifest. Re-reads the
     * manifest when the cache is older than CHECK_INTERVAL (RETRY_INTERVAL after a failure).
     * Once per request.
     *
     * @return array{enabled: bool, plugins: array<string, string>, checked_at: string, error: string}
     */
    private static function latestVersions(): array
    {
        static $result = null;
        if ($result !== null) {
            return $result;
        }
        $enabled = self::checkEnabled();
        $stored  = Config::getConfigurationValues(
            self::CONFIG_CONTEXT,
            [self::MANIFEST_KEY, self::CHECKED_KEY, self::ERROR_KEY]
        );
        $plugins = self::parseManifest((string) ($stored[self::MANIFEST_KEY] ?? '')) ?? [];
        $checked = (string) ($stored[self::CHECKED_KEY] ?? '');
        $error   = (string) ($stored[self::ERROR_KEY] ?? '');

        if ($enabled) {
            $age  = $checked !== '' ? time() - (int) strtotime($checked) : PHP_INT_MAX;
            $wait = $error !== '' ? self::RETRY_INTERVAL : self::CHECK_INTERVAL;
            if ($age >= $wait) {
                [$fresh, $error] = self::fetchManifest();
                $checked = date('Y-m-d H:i:s');
                $values  = [self::CHECKED_KEY => $checked, self::ERROR_KEY => $error];
                if ($fresh !== null) {
                    $plugins = $fresh;
                    $values[self::MANIFEST_KEY] = json_encode(['schema' => 1, 'plugins' => array_map(
                        static fn(string $v): array => ['version' => $v],
                        $fresh
                    )]);
                }
                Config::setConfigurationValues(self::CONFIG_CONTEXT, $values);
            }
        }

        return $result = ['enabled' => $enabled, 'plugins' => $plugins, 'checked_at' => $checked, 'error' => $error];
    }

    /**
     * One HTTPS GET of MANIFEST_URL through GLPI's curl helper (proxy settings included),
     * only if GLPI's server-side URL allowlist accepts it (r9).
     *
     * @return array{0: array<string, string>|null, 1: string} [versions or null, error text]
     */
    private static function fetchManifest(): array
    {
        if (!Toolbox::isUrlSafe(self::MANIFEST_URL)) {
            return [null, 'refused by GLPI_SERVERSIDE_URL_ALLOWLIST'];
        }
        $msgerr = '';
        $curl_error = null;
        $body = Toolbox::callCurl(self::MANIFEST_URL, [
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT        => 5,
        ], $msgerr, $curl_error, true);
        if (!is_string($body) || $body === '') {
            return [null, mb_substr($msgerr !== '' ? (string) $msgerr : 'no answer', 0, 200)];
        }
        $plugins = self::parseManifest($body);
        return $plugins === null ? [null, 'unreadable version list'] : [$plugins, ''];
    }

    /**
     * PURE. {"schema":1,"plugins":{"<key>":{"version":"x.y.z"}}} -> [key => version].
     * Unknown keys and malformed entries are skipped; a wrong shape gives null.
     *
     * @return array<string, string>|null
     */
    private static function parseManifest(string $json): ?array
    {
        if ($json === '') {
            return null;
        }
        $data = json_decode($json, true);
        if (!is_array($data) || ($data['schema'] ?? null) !== 1 || !is_array($data['plugins'] ?? null)) {
            return null;
        }
        $out = [];
        foreach ($data['plugins'] as $key => $entry) {
            $version = is_array($entry) ? ($entry['version'] ?? null) : null;
            if (
                is_string($key) && preg_match('/^[a-z0-9]+$/', $key) === 1
                && is_string($version) && preg_match('/^[vV]?[0-9][0-9A-Za-z.\-+]{0,31}$/', $version) === 1
            ) {
                $out[$key] = $version;
            }
        }
        return $out;
    }

    /** The revision a plugin's own copy of this file declares, or null before r5. */
    private static function copyRevision(string $plugin): ?int
    {
        $dir = Plugin::getPhpDir($plugin);
        if (!is_string($dir)) {
            return null;
        }
        foreach (['/lib/berkahsuite/ConfigTab.php', '/lib/pgnsuite/ConfigTab.php'] as $file) {
            $head = is_file($dir . $file) ? @file_get_contents($dir . $file, false, null, 0, 1024) : false;
            if (is_string($head) && preg_match(self::REVISION_PATTERN, $head, $m) === 1) {
                return (int) $m[1];
            }
        }
        return null;
    }

    /**
     * Plugin sections, the suite's Versions section, and, for core config UPDATE
     * holders, the suite's General section.
     *
     * @return array<string, array{title: string, icon: string, order: int, render: string}>
     */
    private static function allSections(): array
    {
        $sections = self::sections();
        if ($sections !== []) {
            $sections[self::VERSIONS] = [
                'title'  => __('Versions'),
                'icon'   => 'ti ti-versions',
                'order'  => PHP_INT_MAX - 1,
                'render' => self::class . '::renderVersions',
            ];
        }
        if ($sections !== [] && self::canEditLabel()) {
            $sections[self::GENERAL] = [
                'title'  => __('General'),
                'icon'   => 'ti ti-tag',
                'order'  => PHP_INT_MAX,
                'render' => self::class . '::renderGeneral',
            ];
        }
        return $sections;
    }

    /**
     * @return array<string, array{title: string, icon: string, order: int, render: string}>
     */
    private static function sections(): array
    {
        $sections = [];
        foreach (self::providers() as $plugin => $provider) {
            if (
                !is_string($plugin)
                || !preg_match('/^[a-z0-9]+$/', $plugin)
                || !is_string($provider)
                || !Plugin::isPluginActive($plugin)
                || !is_callable($provider)
            ) {
                continue;
            }
            // A provider returns null when the current user may not see its section.
            $section = call_user_func($provider);
            if (
                !is_array($section)
                || !is_string($section['title'] ?? null)
                || !is_string($section['render'] ?? null)
                || !is_callable($section['render'])
            ) {
                continue;
            }
            $sections[$plugin] = [
                'title'  => $section['title'],
                'icon'   => is_string($section['icon'] ?? null) ? $section['icon'] : 'ti ti-settings',
                'order'  => (int) ($section['order'] ?? 500),
                'render' => $section['render'],
            ];
        }

        uasort(
            $sections,
            static fn(array $a, array $b): int => [$a['order'], $a['title']] <=> [$b['order'], $b['title']]
        );

        return $sections;
    }

    /**
     * Section providers under the new hook, then (transition) under the old one for a
     * plugin still on the old shared files. A plugin in both keeps its new entry.
     *
     * @return array<mixed, mixed>
     */
    private static function providers(): array
    {
        global $PLUGIN_HOOKS;

        $new = $PLUGIN_HOOKS[self::HOOK] ?? [];
        $old = $PLUGIN_HOOKS[self::LEGACY_HOOK] ?? [];
        return (is_array($new) ? $new : []) + (is_array($old) ? $old : []);
    }
}
