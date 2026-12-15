<?php

/**
 * PGN Suite — shared settings page under Setup (since ConfigTab r5; login check from r9).
 * CANONICAL COPY: …/Documents/PGN GLPI Suite/shared/pgnsuite/front/pgnsuite.settings.php
 * Every PGN plugin ships this file byte-identical at front/pgnsuite.settings.php.
 * Rights are checked per section inside ConfigTab::displayPage().
 */

include('../../../inc/includes.php');

\Session::checkLoginUser();

\GlpiPlugin\Pgnsuite\ConfigTab::displayPage();
