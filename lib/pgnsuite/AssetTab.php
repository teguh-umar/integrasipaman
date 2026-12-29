<?php

/**
 * Berkah Suite for GLPI — bridge for plugins still on the old shared files (revision r100).
 *
 * Shipped at lib/pgnsuite/AssetTab.php by every plugin on Berkah Suite r10, during the
 * transition only. A plugin not yet upgraded loads its shared classes with the old
 * loader (lib/pgnsuite/load.php r1), which picks, among the ACTIVE plugins, the copy
 * with the highest "(revision rN)" marker that declares the old namespace. This bridge
 * always wins (r100): it loads the current class from lib/berkahsuite/ and gives it the
 * old name GlpiPlugin\Pgnsuite\AssetTab, so the old plugin uses the new code (one menu,
 * one settings page, the new hook names and config context). No class is declared here.
 * Removed in the cleanup release, once no plugin ships the old files.
 *
 * CANONICAL COPY: shared/berkahsuite/bridge/AssetTab.php in the suite repository.
 */

namespace GlpiPlugin\Pgnsuite;

require_once dirname(__DIR__) . '/berkahsuite/load.php';
\GlpiPlugin\Berkahsuite\load('AssetTab', dirname(__DIR__, 2));