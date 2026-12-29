<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * PBI Insights page: reads JumpServer session/command/login/sharing detail
 * directly from the jumpserver_pbi_views MySQL schema (a separate ETL
 * project's reporting views - see
 * docs/superpowers/specs/2026-08-26-jumpserver-pbi-insights-tab-design.md),
 * via inc/pbiconnection.class.php's dedicated read-only connection.
 * Rendered through GLPI's own Html::header()/Html::footer() (unlike
 * front/export.php's standalone-CSS view mode) so it inherits GLPI's
 * active theme/dark mode for free.
 *
 * Access is deliberately gated to config-right holders (not merely any
 * authenticated user like front/export.php): this page surfaces PAM
 * audit detail (executed commands, privileged usernames, login-failure
 * detail) from a separate database, not just this plugin's own thin
 * event log - see PluginIntegrasipamanMenu::entry(), which hides the
 * menu options for this page under the same right check.
 * -------------------------------------------------------------------------
 */

include('../../../inc/includes.php');
include_once(__DIR__ . '/../inc/config.class.php');
include_once(__DIR__ . '/../inc/pbiconnection.class.php');
include_once(__DIR__ . '/../inc/report.class.php');

Session::checkLoginUser();
// v2.0.0: gated on the plugin's own right (READ) instead of core `config`
// UPDATE, which used to hand the whole of Setup > General to anyone who
// needed these reports.
include_once(__DIR__ . '/../inc/profile.class.php');
Session::checkRight(PluginIntegrasipamanProfile::RIGHT_REPORT, READ);

/**
 * Render one PBI section: a heading, a one-line row-count KPI, and a
 * table - or, if $rows is null, a plain inline error message instead of
 * attempting to render a table.
 *
 * @param array<int, array<string, mixed>>|null $rows    Rows to render, or null on failure.
 * @param array<string, string>                 $columns Map of row key => column label, in display order.
 */
function jumpserver_pbi_render_section(string $title, ?array $rows, array $columns, int $row_limit): void
{
    echo '<div class="card mb-4">';
    echo '<div class="card-header"><h3 class="card-title">' . htmlescape($title) . '</h3></div>';
    echo '<div class="card-body">';

    if ($rows === null) {
        echo '<div class="alert alert-danger mb-0">'
            . htmlescape(__('Could not connect to the PBI reporting database. Check the configuration in Setup > Plugins > JumpServer Integration.', 'integrasipaman'))
            . '</div>';
        echo '</div></div>';
        return;
    }

    if (count($rows) >= $row_limit) {
        echo '<p class="text-muted">' . htmlescape(sprintf(
            __('Showing the most recent %d rows (there may be more in the last 30 days).', 'integrasipaman'),
            $row_limit
        )) . '</p>';
    } else {
        echo '<p class="text-muted">' . htmlescape(sprintf(
            _n('%d row in the last 30 days.', '%d rows in the last 30 days.', count($rows), 'integrasipaman'),
            count($rows)
        )) . '</p>';
    }

    if (empty($rows)) {
        echo '</div></div>';
        return;
    }

    echo '<div class="table-responsive"><table class="table table-striped table-hover card-table">';
    echo '<thead><tr>';

    foreach ($columns as $label) {
        echo '<th>' . htmlescape($label) . '</th>';
    }

    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        echo '<tr>';

        foreach (array_keys($columns) as $key) {
            $value = (string) ($row[$key] ?? '');

            if ($key === 'command_text') {
                // Long shell commands would otherwise blow out the table
                // width; full text is available in the underlying view
                // for anyone querying it directly.
                $value = mb_substr($value, 0, 80);
            }

            echo '<td>' . htmlescape($value) . '</td>';
        }

        echo '</tr>';
    }

    echo '</tbody></table></div>';
    echo '</div></div>';
}

// Resolved before Html::header() because the active tab is also the menu
// option to highlight ('insights' / 'report' are both options of this
// plugin's entry in the shared suite menu - see inc/menu.class.php).
$tab = (($_GET['tab'] ?? 'insights') === 'report') ? 'report' : 'insights';

Html::header(
    $tab === 'report'
        ? __('Command Audit Report', 'integrasipaman')
        : __('JumpServer PBI Insights', 'integrasipaman'),
    '',
    \GlpiPlugin\Berkahsuite\Menu::SECTOR,
    'integrasipaman',
    $tab
);
\GlpiPlugin\Berkahsuite\Menu::renderSubNav('integrasipaman', $tab);

// No tab bar of its own any more: the sub-nav above lists both tabs next to
// the plugin's other pages, and a second bar under it would repeat them.

if ($tab === 'report') {
    PluginIntegrasipamanReport::renderReportTab($_GET);
    Html::footer();
    return;
}

include_once(__DIR__ . '/../inc/dashboard.class.php');

// KPI strip (this plugin's own event-log totals, last 30 days) above the
// PBI-database detail tables - see PluginIntegrasipamanDashboard::renderOverview().
PluginIntegrasipamanDashboard::renderOverview();

// v3.11.0: the PBI reporting database belongs to the connection, and not
// every connection has one.
// v4.0.0: the one that serves the entity the viewer is working in - never
// simply "the" connection, or a user of an entity it does not serve would
// be shown its reporting database.
$pbi_connection = PluginIntegrasipamanConnection::forActiveEntity();

$pbi_host     = $pbi_connection?->get('pbi_db_host') ?? '';
$pbi_port     = $pbi_connection?->get('pbi_db_port') ?? '';
$pbi_database = $pbi_connection?->get('pbi_db_name') ?? '';
$pbi_user     = $pbi_connection?->get('pbi_db_user') ?? '';
$pbi_password = $pbi_connection?->pbiDbPassword() ?? '';

$row_limit = 100;

if ($pbi_host === '') {
    echo '<div class="alert alert-warning">'
        . htmlescape(__('PBI reporting database is not configured. Set it up in Setup > Plugins > JumpServer Integration.', 'integrasipaman'))
        . '</div>';
} else {
    $pbi_connection = new PluginIntegrasipamanPbiConnection(
        $pbi_host,
        $pbi_port,
        $pbi_database,
        $pbi_user,
        $pbi_password
    );

    // v4.5.0: every section is fetched before anything is drawn, so the page
    // can tell "the reporting database is unreachable" (one fact, said once)
    // from "this one view came back empty". Before, an unreachable database
    // produced four identical red boxes, each inside its own card - four
    // copies of one message, pushing the figures above them off the screen.
    $sections = [
        [
            __('Sessions', 'integrasipaman'),
            PluginIntegrasipamanPbiConnection::VIEW_SESSIONS,
            [
                'date_start'      => __('Date', 'integrasipaman'),
                'user_display'    => __('User', 'integrasipaman'),
                'asset'           => __('Asset', 'integrasipaman'),
                'protocol'        => __('Protocol', 'integrasipaman'),
                'duration_bucket' => __('Duration', 'integrasipaman'),
                'session_status'  => __('Status', 'integrasipaman'),
                'client_ip'       => __('IP Address', 'integrasipaman'),
            ],
        ],
        [
            __('Commands', 'integrasipaman'),
            PluginIntegrasipamanPbiConnection::VIEW_COMMANDS,
            [
                'executed_at'  => __('Date', 'integrasipaman'),
                'user'         => __('User', 'integrasipaman'),
                'asset'        => __('Asset', 'integrasipaman'),
                'command_text' => __('Command', 'integrasipaman'),
                'risk_label'   => __('Risk', 'integrasipaman'),
            ],
        ],
        [
            __('Login Monitor', 'integrasipaman'),
            PluginIntegrasipamanPbiConnection::VIEW_LOGIN_FAILURES,
            [
                'login_time' => __('Date', 'integrasipaman'),
                'username'   => __('Username', 'integrasipaman'),
                'ip_address' => __('IP Address', 'integrasipaman'),
                'ip_type'    => __('IP Type', 'integrasipaman'),
                'mfa_type'   => __('MFA', 'integrasipaman'),
                'reason'     => __('Reason', 'integrasipaman'),
            ],
        ],
        [
            __('Session Sharing', 'integrasipaman'),
            PluginIntegrasipamanPbiConnection::VIEW_SESSION_SHARING,
            [
                'shared_at'      => __('Shared At', 'integrasipaman'),
                'sharer_display' => __('Sharer', 'integrasipaman'),
                'session_owner'  => __('Session Owner', 'integrasipaman'),
                'asset_name'     => __('Asset', 'integrasipaman'),
                'access_mode'    => __('Access Mode', 'integrasipaman'),
                'share_status'   => __('Status', 'integrasipaman'),
                'risk_level'     => __('Risk', 'integrasipaman'),
            ],
        ],
    ];

    $fetched = [];
    foreach ($sections as [$title, $view, $columns]) {
        $fetched[] = [$title, $pbi_connection->fetchRows($view, $row_limit), $columns];
    }

    if ($pbi_connection->failedToConnect()) {
        // One line, no card, no red block: the figures from this plugin's own
        // event log are above and are still worth reading. The detail tables
        // are simply absent, which is the honest way to show that there is
        // nothing to show.
        echo '<p class="text-muted">'
            . '<i class="ti ti-database-off me-1"></i>'
            . htmlescape(__('The PBI reporting database is unreachable, so the detail tables are not available. The figures above come from the event log this plugin keeps itself and are unaffected.', 'integrasipaman'))
            . ' <a href="' . htmlescape(Plugin::getWebDir('integrasipaman')) . '/front/config.form.php">'
            . htmlescape(__('Check the configuration', 'integrasipaman')) . '</a>'
            . '</p>';
    } else {
        foreach ($fetched as [$title, $rows, $columns]) {
            jumpserver_pbi_render_section($title, $rows, $columns, $row_limit);
        }
    }
}

Html::footer();
