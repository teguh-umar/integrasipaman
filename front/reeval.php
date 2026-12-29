<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * Config-gated "Re-evaluate now" trigger for the command risk evaluation.
 * POST-only (triggered from the button on the configuration page). Runs
 * PluginIntegrasipamanRiskEval::evaluateStale() with a ~20-second wall-clock
 * budget so it cannot hit the nginx/php-fpm request timeout; the
 * evaluate_commands cron (every 15 min) finishes whatever is left.
 * -------------------------------------------------------------------------
 */

include('../../../inc/includes.php');
include_once(__DIR__ . '/../inc/config.class.php');
include_once(__DIR__ . '/../inc/correlation.class.php');
include_once(__DIR__ . '/../inc/riskeval.class.php');

Session::checkLoginUser();
// v2.0.0: gated on the plugin's own right (UPDATE) instead of core `config`
// UPDATE - see inc/profile.class.php.
include_once(__DIR__ . '/../inc/profile.class.php');
Session::checkRight(PluginIntegrasipamanProfile::RIGHT_CONFIG, UPDATE);

// A GET here is a reload of the result page, a bookmark, or the login redirect
// after an expired session replaying the old URL. It runs nothing (the work is
// POST-only, CSRF-checked). 4.16.0-rc5: back to Setup with a note instead of
// GLPI 11's BadRequest error page, which read as a crash.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    Session::addMessageAfterRedirect(
        __('Nothing was re-evaluated: press "Re-evaluate now" on this page to run it.', 'integrasipaman')
    );
    Html::redirect(Plugin::getWebDir('integrasipaman') . '/front/config.form.php');
}

// No manual Session::checkCSRF() here: GLPI's Kernel-level CheckCsrfListener
// already validated and single-use-consumed the token for this POST before
// this legacy file loaded; a second check would always fail.

Html::header(
    __('Re-evaluate JumpServer commands', 'integrasipaman'),
    '',
    \GlpiPlugin\Berkahsuite\Menu::SECTOR,
    'integrasipaman',
    'setup'
);
\GlpiPlugin\Berkahsuite\Menu::renderSubNav('integrasipaman', 'setup');

try {
    PluginIntegrasipamanCorrelation::resolveAll(10.0);
} catch (\Throwable $e) {
    trigger_error('reeval: correlation resolve failed: ' . $e->getMessage(), E_USER_WARNING);
}

$r         = PluginIntegrasipamanRiskEval::evaluateStale(2000, 20.0);
$evaluated = $r['evaluated'];
$remaining = $r['stale_remaining'];

echo '<div class="card"><div class="card-body">';
echo '<p>' . htmlescape(sprintf(
    __('Evaluated %1$d command row(s). %2$d still stale.', 'integrasipaman'),
    $evaluated,
    $remaining
)) . '</p>';

if ($remaining > 0) {
    echo '<p class="text-muted">' . htmlescape(__('The "Classify JumpServer command records" cron (every 15 minutes) will finish the rest.', 'integrasipaman')) . '</p>';
}

echo '<a class="btn btn-primary" href="' . Plugin::getWebDir('integrasipaman') . '/front/config.form.php">'
    . htmlescape(__('Back to configuration', 'integrasipaman')) . '</a>';
echo '</div></div>';

Html::footer();
