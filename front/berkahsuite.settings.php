<?php

/**
 * Berkah Suite for GLPI — shared settings page under Setup (ConfigTab r10).
 * CANONICAL COPY: shared/berkahsuite/front/berkahsuite.settings.php in the suite repository.
 * Every suite plugin ships this file byte-identical at front/berkahsuite.settings.php.
 * Rights are checked per section inside ConfigTab::displayPage().
 */

include('../../../inc/includes.php');

\Session::checkLoginUser();

\GlpiPlugin\Berkahsuite\ConfigTab::displayPage();
