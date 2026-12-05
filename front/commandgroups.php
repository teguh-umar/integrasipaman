<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * 4.16.0-rc4: the command groups of one connection's JumpServer, as command
 * category lines, for the "Import from JumpServer" button on Setup > Risk
 * Rules. JSON. Read-only: it changes nothing; the operator reviews the lines
 * in the textarea and saves the form.
 *
 * The connection must be one the admin may edit (visible(), entity-checked),
 * so an id from another entity answers 403 like a missing one.
 * -------------------------------------------------------------------------
 */

include('../../../inc/includes.php');

Session::checkLoginUser();

include_once(__DIR__ . '/../inc/profile.class.php');
Session::checkRight(PluginIntegrasipamanProfile::RIGHT_CONFIG, UPDATE);

include_once(__DIR__ . '/../inc/commandgroups.class.php');
include_once(__DIR__ . '/../inc/serverlabel.class.php');

header('Content-Type: application/json; charset=UTF-8');

// 4.16.2: JSON_HEX_* so the reply holds no raw < > & ' ", even if a browser ever read it as HTML
// (defence in depth; flagged by the suite CI's Semgrep echoed-request rule). JSON parsers are unaffected.
// The flags are written out in each call so a scanner can see them.

$connection = PluginIntegrasipamanConnection::visible(true)[(int) ($_GET['connection_id'] ?? 0)] ?? null;
if ($connection === null) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'message' => __('That connection does not exist, or belongs to an entity you are not working in.', 'integrasipaman')], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}

// Names already in the textarea (one per line), so an operator's own
// category is never duplicated or replaced.
$existing = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', (string) ($_GET['names'] ?? '')) ?: [])));

$groups = PluginIntegrasipamanCommandGroups::fetch($connection);
if ($groups === null) {
    $message = PluginIntegrasipamanServerLabel::in(__('The command groups could not be read from {server}. Check the connection, and that its access key may read ACL command groups.', 'integrasipaman'));
    echo json_encode(['ok' => false, 'message' => $message], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    exit;
}

$result = PluginIntegrasipamanCommandGroups::toCategoryLines($groups, $existing);

$parts = [sprintf(
    _n('%1$d command group read, %2$d category added below.', '%1$d command groups read, %2$d categories added below.', count($groups), 'integrasipaman'),
    count($groups),
    count($result['lines'])
)];
if ($result['skipped'] !== []) {
    $parts[] = sprintf(__('Skipped: %s.', 'integrasipaman'), implode('; ', $result['skipped']));
}
if ($result['commas'] > 0) {
    $parts[] = sprintf(__('%d command(s) holding a comma were left out (the list cannot store them).', 'integrasipaman'), $result['commas']);
}
if ($result['lines'] !== []) {
    $parts[] = __('Review the lines, then Save. Nothing is stored until you do.', 'integrasipaman');
}

echo json_encode([
    'ok'      => true,
    'lines'   => $result['lines'],
    'message' => implode(' ', $parts),
], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_INVALID_UTF8_SUBSTITUTE);
