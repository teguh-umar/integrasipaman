<?php

/**
 * PGN Suite — loader for the shared classes (revision r1).
 *
 * Loads ConfigTab, Menu or AssetTab from the active suite plugin whose copy has the
 * highest "(revision rN)" marker, instead of from whichever plugin GLPI loads first.
 * GLPI fills Plugin::getPlugins() with every active plugin before it runs any
 * plugin_init_*, so the copies of plugins not loaded yet can be compared on disk.
 * Only ACTIVATED plugins count: a deactivated plugin never supplies code.
 * On any problem (empty plugin list, unreadable file, error) the calling plugin's
 * own copy is loaded, which is what the plain class_exists() call site did before.
 *
 * Call from setup.php, where the class_exists() blocks were:
 *     require_once __DIR__ . '/lib/pgnsuite/load.php';
 *     \GlpiPlugin\Pgnsuite\load('ConfigTab', __DIR__);
 *
 * This file is first-wins itself (function_exists guard), so it is kept short and
 * should almost never change. Design: docs/pgnsuite-r8-loader-design.md (suite).
 *
 * CANONICAL COPY: …/Documents/PGN GLPI Suite/shared/pgnsuite/load.php
 * Every PGN plugin ships this file byte-identical at lib/pgnsuite/load.php.
 * Never edit a plugin's copy on its own — change the canonical copy and redistribute.
 */

namespace GlpiPlugin\Pgnsuite;

if (!function_exists(__NAMESPACE__ . '\\load')) {
    /**
     * Load \GlpiPlugin\Pgnsuite\<$class> from the newest active copy, or from $ownDir.
     */
    function load(string $class, string $ownDir): void
    {
        if (class_exists(__NAMESPACE__ . '\\' . $class, false)) {
            return;
        }
        $ownDir = rtrim($ownDir, '/\\');
        $choice = ['key' => basename($ownDir), 'path' => $ownDir . '/lib/pgnsuite/' . $class . '.php', 'revision' => null];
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
            $choice = ['key' => basename($ownDir), 'path' => $ownDir . '/lib/pgnsuite/' . $class . '.php', 'revision' => null];
        }
        if (!class_exists(__NAMESPACE__ . '\\' . $class, false)) {
            require_once $ownDir . '/lib/pgnsuite/' . $class . '.php';
        }
        loaded($class, $choice);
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
        $own = ['key' => basename($ownDir), 'path' => $ownDir . '/lib/pgnsuite/' . $class . '.php', 'revision' => null];
        if (!in_array($class, ['ConfigTab', 'Menu', 'AssetTab'], true)) {
            return $own;
        }
        $best = null;
        $candidates = [$own['key'] => $ownDir] + $dirs;
        foreach ($candidates as $key => $dir) {
            if (!is_string($key) || preg_match('/^[a-z0-9]+$/', $key) !== 1) {
                continue;
            }
            $path = rtrim($dir, '/\\') . '/lib/pgnsuite/' . $class . '.php';
            $head = $read($path);
            if (!is_string($head) || !str_contains($head, 'namespace GlpiPlugin\\Pgnsuite;')) {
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
}
