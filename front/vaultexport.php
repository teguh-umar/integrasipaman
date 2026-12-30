<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * Vault export (4.18.0): two CSV files for grcmanager's Privileged accounts
 * page, source "Privileged access management (PAM) solution". See
 * inc/vaultexport.class.php.
 *
 * Seeing the page and downloading needs the report right (as the Admin users
 * review). Nothing here calls JumpServer and nothing is written anywhere:
 * the files are built from the tables the weekly entitlement pull fills.
 * -------------------------------------------------------------------------
 */

include('../../../inc/includes.php');

Session::checkLoginUser();

include_once(__DIR__ . '/../inc/profile.class.php');
Session::checkRight(PluginIntegrasipamanProfile::RIGHT_REPORT, READ);

include_once(__DIR__ . '/../inc/vaultexport.class.php');
include_once(__DIR__ . '/../inc/exporter.class.php');

$V    = 'PluginIntegrasipamanVaultExport';
$A    = 'PluginIntegrasipamanAdminReview';
$self = Plugin::getWebDir('integrasipaman') . '/front/vaultexport.php';
$now  = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');

$settings    = $A::settings(Config::getConfigurationValues(PluginIntegrasipamanConfig::CONFIG_CONTEXT));
$connections = $A::visibleConnections();
$cid         = (int) ($_GET['connection'] ?? 0);
if (!isset($connections[$cid])) {
    $cid = $connections === [] ? 0 : (int) array_key_first($connections);
}
$connection = $connections[$cid] ?? null;
$all        = ($_GET['accounts'] ?? '') === 'all';

$data  = $connection !== null ? $V::load($connection) : null;
$built = $data !== null
    ? $V::build($data, $settings['roles'], 'JumpServer ' . $connection->label(), $all, $now)
    : null;

// --- downloads: before any HTML --------------------------------------------------
$kind = (string) ($_GET['download'] ?? '');
if ($built !== null && ($kind === $V::KIND_MEMBERS || $kind === $V::KIND_ITEMS)) {
    $stamp = date('Ymd_His', strtotime($now));
    if ($kind === $V::KIND_MEMBERS) {
        PluginIntegrasipamanExporter::sendCsv('JumpServer_vault_members_' . $cid . '_' . $stamp . '.csv', $V::MEMBER_COLUMNS, $built['members']);
    } else {
        PluginIntegrasipamanExporter::sendCsv('JumpServer_vault_items_' . $cid . '_' . $stamp . '.csv', $V::ITEM_COLUMNS, $built['items']);
    }
    exit;
}

Html::header(
    __('Vault export', 'integrasipaman'),
    '',
    \GlpiPlugin\Berkahsuite\Menu::SECTOR,
    'integrasipaman',
    'vaultexport'
);
\GlpiPlugin\Berkahsuite\Menu::renderSubNav('integrasipaman', 'vaultexport');

echo '<div class="card"><div class="card-body">';

echo '<p>' . htmlescape(__('Two files for the Privileged accounts page of GRC & Compliance (grcmanager): JumpServer is the privileged access management solution that keeps the shared and privileged accounts. Download both files, then on that page import each one with the source "Privileged access management (PAM) solution": the members as "Vault members (who has access)", the accounts as "Vault items (shared accounts)". Only metadata is in the files, never a password or key.', 'integrasipaman')) . '</p>';

if ($connection === null) {
    echo '<p>' . htmlescape(__('No JumpServer connection serves the entities you are working in.', 'integrasipaman')) . '</p>';
    echo '</div></div>';
    Html::footer();
    return;
}

echo '<form method="get" action="' . htmlescape($self) . '" class="row g-2 align-items-end mb-3">';
if (count($connections) > 1) {
    echo '<div class="col-auto"><label class="form-label" for="ve-conn">' . htmlescape(__('Connection', 'integrasipaman')) . '</label>'
        . '<select class="form-select" id="ve-conn" name="connection">';
    foreach ($connections as $id => $c) {
        echo '<option value="' . (int) $id . '"' . ($id === $cid ? ' selected' : '') . '>' . htmlescape($c->label()) . '</option>';
    }
    echo '</select></div>';
} else {
    echo Html::hidden('connection', ['value' => $cid]);
}
echo '<div class="col-auto"><div class="form-check mb-2"><input class="form-check-input" type="checkbox" id="ve-all" name="accounts" value="all"'
    . ($all ? ' checked' : '') . '>'
    . '<label class="form-check-label" for="ve-all">' . htmlescape(__('All accounts, not only the privileged ones', 'integrasipaman')) . '</label></div></div>';
echo '<div class="col-auto"><button type="submit" class="btn btn-primary">' . htmlescape(__('Apply', 'integrasipaman')) . '</button></div>';
echo '</form>';

$query = ['connection' => $cid] + ($all ? ['accounts' => 'all'] : []);
$na    = __('not collected yet', 'integrasipaman');

echo '<table class="table table-sm w-auto"><tbody>';
echo '<tr><th>' . htmlescape(__('Vault members', 'integrasipaman')) . '</th><td>'
    . htmlescape(sprintf(__('%d JumpServer user(s) with an email address', 'integrasipaman'), count($built['members']))) . '</td><td>'
    . htmlescape(sprintf(__('Users pulled: %s', 'integrasipaman'), $data['users_pulled'] !== '' ? Html::convDateTime($data['users_pulled']) : $na)) . '</td><td>'
    . '<a class="btn btn-outline-secondary btn-sm" href="' . htmlescape($self . '?' . http_build_query($query + ['download' => $V::KIND_MEMBERS])) . '">'
    . '<i class="ti ti-download me-1"></i>' . htmlescape(__('Download members CSV', 'integrasipaman')) . '</a></td></tr>';
echo '<tr><th>' . htmlescape(__('Vault items', 'integrasipaman')) . '</th><td>'
    . htmlescape(sprintf(
        $all ? __('%1$d account(s) of %2$d', 'integrasipaman') : __('%1$d privileged account(s) of %2$d', 'integrasipaman'),
        count($built['items']),
        $built['accounts_total']
    )) . '</td><td>'
    . htmlescape(sprintf(__('Accounts pulled: %s', 'integrasipaman'), $data['accounts_pulled'] !== '' ? Html::convDateTime($data['accounts_pulled']) : $na)) . '</td><td>'
    . '<a class="btn btn-outline-secondary btn-sm" href="' . htmlescape($self . '?' . http_build_query($query + ['download' => $V::KIND_ITEMS])) . '">'
    . '<i class="ti ti-download me-1"></i>' . htmlescape(__('Download items CSV', 'integrasipaman')) . '</a></td></tr>';
echo '</tbody></table>';

$notes = [];
if ($built['without_email'] > 0) {
    $notes[] = sprintf(
        __('%d JumpServer user(s) have no email address and are left out of the members file: grcmanager identifies a vault member by email.', 'integrasipaman'),
        $built['without_email']
    );
}
if ($data['accounts_pulled'] === '') {
    $notes[] = __('No account has been collected yet. The accounts are read by the weekly entitlement pull; the JumpServer API key needs the right to list accounts (metadata only).', 'integrasipaman');
}
$notes[] = __('Holders of an account are the people a live permission rule lets use it on its asset (directly or through a user group), by email, else by login. "Date changed" is when JumpServer last changed the secret; "Created" is used by grcmanager when it was never changed.', 'integrasipaman');
$notes[] = sprintf(
    __('Role "admin" follows the JumpServer roles of the Admin users review settings (%s). MFA is empty when JumpServer did not send it.', 'integrasipaman'),
    $settings['roles_text'] !== '' ? $settings['roles_text'] : '-'
);
echo '<ul class="mb-0">';
foreach ($notes as $note) {
    echo '<li>' . htmlescape($note) . '</li>';
}
echo '</ul>';

echo '</div></div>';

Html::footer();
