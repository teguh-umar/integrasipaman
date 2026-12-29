<?php

/**
 * Berkah Suite for GLPI — loader for the shared classes (revision r2).
 *
 * Loads ConfigTab, Menu or AssetTab from the active suite plugin whose copy has the
 * highest "(revision rN)" marker, instead of from whichever plugin GLPI loads first.
 * GLPI fills Plugin::getPlugins() with every active plugin before it runs any
 * plugin_init_*, so the copies of plugins not loaded yet can be compared on disk.
 * Only ACTIVATED plugins count: a deactivated plugin never supplies code.
 * On any problem (empty plugin list, unreadable file, error) the calling plugin's
 * own copy is loaded.
 *
 * r2 (rename to Berkah Suite, shared r10): same choice as r1 (lib/pgnsuite/load.php),
 * under the new namespace and folder, plus two transition duties:
 *   - every loaded class is also made available under its old name
 *     (GlpiPlugin\Pgnsuite\<Class>), so a plugin still on the old shared files uses
 *     this code: one menu, one settings page, the new hook names and config context;
 *   - once, the old "pgnsuite" settings (label, version_check) are copied into the
 *     new "berkahsuite" context, if that context has none yet.
 * Both go away in a cleanup release once no plugin ships the old files.
 *
 * Call from setup.php:
 *     require_once __DIR__ . '/lib/berkahsuite/load.php';
 *     \GlpiPlugin\Berkahsuite\load('ConfigTab', __DIR__);
 *
 * This file is first-wins itself (function_exists guard), so it is kept short and
 * should almost never change. Design: docs/berkah-suite-rename-plan.md (suite).
 *
 * CANONICAL COPY: shared/berkahsuite/load.php in the suite repository.
 * Every suite plugin ships this file byte-identical at lib/berkahsuite/load.php.
 * Never edit a plugin's copy on its own — change the canonical copy and redistribute.
 */

namespace GlpiPlugin\Berkahsuite;

if (!function_exists(__NAMESPACE__ . '\\load')) {
    /**
     * Load \GlpiPlugin\Berkahsuite\<$class> from the newest active copy, or from $ownDir.
     */
    function load(string $class, string $ownDir): void
    {
        migrateLegacyConfig();
        if (class_exists(__NAMESPACE__ . '\\' . $class, false)) {
            legacyAlias($class);
            return;
        }
        $ownDir = rtrim($ownDir, '/\\');
        $choice = ['key' => basename($ownDir), 'path' => $ownDir . '/lib/berkahsuite/' . $class . '.php', 'revision' => null];
        try {
            if (in_array($class, ['ConfigTab', 'Menu', 'AssetTab'], true)) {
                $dirs = [];
                foreach (\Plugin::getPlugins() as $key) {
                    $dir = is_string($key) && preg_match('/^[a-z0-9]+$/', $key) === 1 ? \Plugin::getPhpDir($key) : false;
                    if (is_string($dir) && $dir !== '') {
                        $dirs[$key] = $dir;
                    }
                }
                $choice = pick($class, $ownDir, $dirs, static function (string $path): ?string {
                    $head = is_file($path) ? @file_get_contents($path, false, null, 0, 8192) : false;
                    return is_string($head) ? $head : null;
                });
                require_once $choice['path'];
            }
        } catch (\Throwable $e) {
            $choice = ['key' => basename($ownDir), 'path' => $ownDir . '/lib/berkahsuite/' . $class . '.php', 'revision' => null];
        }
        if (!class_exists(__NAMESPACE__ . '\\' . $class, false)) {
            require_once $ownDir . '/lib/berkahsuite/' . $class . '.php';
        }
        loaded($class, $choice);
        legacyAlias($class);
    }

    /**
     * Pure choice, no GLPI and no file access of its own ($read returns a file's head or null).
     * The own copy comes first and wins a tie; a copy counts only if it declares the suite
     * namespace; a missing marker is revision 0.
     *
     * @param array<string, string> $dirs active plugin key => plugin directory
     * @param callable(string): ?string $read
     * @return array{key: string, path: string, revision: int|null}
     */
    function pick(string $class, string $ownDir, array $dirs, callable $read): array
    {
        $ownDir = rtrim($ownDir, '/\\');
        $own = ['key' => basename($ownDir), 'path' => $ownDir . '/lib/berkahsuite/' . $class . '.php', 'revision' => null];
        if (!in_array($class, ['ConfigTab', 'Menu', 'AssetTab'], true)) {
            return $own;
        }
        $best = null;
        $candidates = [$own['key'] => $ownDir] + $dirs;
        foreach ($candidates as $key => $dir) {
            if (!is_string($key) || preg_match('/^[a-z0-9]+$/', $key) !== 1) {
                continue;
            }
            $path = rtrim($dir, '/\\') . '/lib/berkahsuite/' . $class . '.php';
            $head = $read($path);
            if (!is_string($head) || !str_contains($head, 'namespace GlpiPlugin\\Berkahsuite;')) {
                continue;
            }
            $revision = preg_match('/\(revision r(\d+)\)/', $head, $m) === 1 ? (int) $m[1] : 0;
            if ($best === null || $revision > $best['revision']) {
                $best = ['key' => $key, 'path' => $path, 'revision' => $revision];
            }
        }
        return $best ?? $own;
    }

    /**
     * What load() chose per class (for the Versions section); with arguments, records one.
     *
     * @return array<string, array{key: string, path: string, revision: int|null}>
     */
    function loaded(string $class = '', array $choice = []): array
    {
        static $map = [];
        if ($class !== '') {
            $map[$class] = $choice;
        }
        return $map;
    }

    /**
     * Transition: make \GlpiPlugin\Pgnsuite\<$class> the same class, unless a plugin
     * that loaded before the bridge existed already declared the old class itself.
     * Returns true when the old name now points at this code.
     */
    function legacyAlias(string $class): bool
    {
        if (!in_array($class, ['ConfigTab', 'Menu', 'AssetTab'], true)) {
            return false;
        }
        $new = __NAMESPACE__ . '\\' . $class;
        $old = 'GlpiPlugin\\Pgnsuite\\' . $class;
        if (!class_exists($new, false)) {
            return false;
        }
        if (!class_exists($old, false)) {
            class_alias($new, $old);
        }
        return (new \ReflectionClass($old))->getName() === $new;
    }

    /**
     * Transition: copy the old suite settings once. Runs at most once per request and
     * changes nothing when the new context already has a value; when the old context has
     * none either, it stores the default version_check '1' so the check is not repeated.
     */
    function migrateLegacyConfig(): void
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if (!class_exists('Config', false) || !method_exists('Config', 'getConfigurationValues')) {
            return;
        }
        try {
            $keys = ['label', 'version_check'];
            $new = \Config::getConfigurationValues('berkahsuite', $keys);
            if (is_array($new) && $new !== []) {
                return;
            }
            $old = \Config::getConfigurationValues('pgnsuite', $keys);
            $copy = is_array($old) ? array_intersect_key($old, array_flip($keys)) : [];
            // Nothing to copy: store the default once, so later requests stop looking.
            \Config::setConfigurationValues('berkahsuite', $copy !== [] ? $copy : ['version_check' => '1']);
        } catch (\Throwable $e) {
            // Never block plugin loading; the defaults apply until the next request.
        }
    }
}
