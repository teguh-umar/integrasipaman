<?php

/**
 * Berkah Suite for GLPI — the settings page under its address before the rename
 * (transition stub, ConfigTab r10). Same page as front/berkahsuite.settings.php, so
 * bookmarks and links that still use the old address keep working. Removed in the
 * cleanup release.
 * CANONICAL COPY: shared/berkahsuite/front/pgnsuite.settings.php in the suite repository.
 * Every suite plugin ships this file byte-identical at front/pgnsuite.settings.php.
 */

include('../../../inc/includes.php');

\Session::checkLoginUser();

\GlpiPlugin\Berkahsuite\ConfigTab::displayPage();
