<?php
// Standalone. Run: php glpi/plugins/integrasipaman/tests/commandgroups_test.php
//
// 4.16.0-rc4: JumpServer command groups -> command category lines, and the
// wiring of the "Import from JumpServer" button and its endpoint.
error_reporting(E_ALL & ~E_DEPRECATED);
define('GLPI_ROOT', __DIR__);

if (!function_exists('__')) { function __($s, $d = null) { return $s; } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($s, $e = null) { return strtolower((string) $s); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $start, $length = null, $e = null) { return $length === null ? substr((string) $s, $start) : substr((string) $s, $start, $length); } }

class CommonGLPI {}
class CommonDBTM extends CommonGLPI {}

require __DIR__ . '/../inc/commandgroups.class.php';
require __DIR__ . '/../inc/riskeval.class.php';

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }
$G = 'PluginIntegrasipamanCommandGroups';

$groups = [
    ['name' => 'Service Control', 'type' => ['value' => 'command', 'label' => 'Command'], 'content' => "systemctl restart\nservice \n\n# note\nSYSTEMCTL RESTART"],
    ['name' => 'Patterns', 'type' => ['value' => 'regex', 'label' => 'Regex'], 'content' => "^rm\\s+-rf"],
    ['name' => 'Bare type', 'type' => 'command', 'content' => "reboot"],
    ['name' => 'Empty', 'type' => 'command', 'content' => "\n  \n"],
    ['name' => 'Privilege Escalation', 'type' => 'command', 'content' => "sudo"],
    ['name' => 'Odd: name', 'type' => 'command', 'content' => "cut -d, -f1\nawk"],
    ['name' => str_repeat('L', 40), 'type' => 'command', 'content' => "ls"],
    'not an array',
];
$r = $G::toCategoryLines($groups, ['privilege escalation']);

check($r['lines'][0] === 'Service Control: systemctl restart, service',
      'a command group becomes one line; blank, # and duplicate (case-insensitive) commands are dropped (got ' . json_encode($r['lines'][0] ?? null) . ')');
check(in_array('Bare type: reboot', $r['lines'], true), 'a bare string type is read as well as the DRF {value,label} shape');
check(!preg_grep('/^Patterns:/', $r['lines']) && in_array('Patterns (regular expression)', $r['skipped'], true),
      'a regex group is skipped and reported');
check(in_array('Empty (no command)', $r['skipped'], true), 'a group with no command is skipped and reported');
check(!preg_grep('/^Privilege Escalation:/', $r['lines']) && in_array('Privilege Escalation (already in the list)', $r['skipped'], true),
      'a name already in the list (case ignored) is never duplicated or replaced');
check(in_array('Odd - name: awk', $r['lines'], true) && $r['commas'] === 1,
      'a colon in the name is replaced (the list splits on the first colon); a command with a comma is left out and counted');
check(in_array(str_repeat('L', 32) . ': ls', $r['lines'], true), 'a name is cut to 32 characters, what the list stores');
check(count($r['lines']) === 4, 'four lines in all (got ' . count($r['lines']) . ')');

// The lines parse back into the categories the evaluator uses.
$parsed = PluginIntegrasipamanRiskEval::parseCategories(implode("\n", $r['lines']));
check(($parsed['Service Control'] ?? null) === ['systemctl restart', 'service'], 'the imported lines parse back into categories');
check(PluginIntegrasipamanRiskEval::categoryFor('sudo systemctl restart nginx', $parsed) === 'Service Control',
      'and a command is categorised by them');

// Two groups with the same name: the first wins, as in the list itself.
$r2 = $G::toCategoryLines([['name' => 'A', 'content' => 'x'], ['name' => 'a', 'content' => 'y']]);
check($r2['lines'] === ['A: x'] && count($r2['skipped']) === 1, 'a second group with the same name is skipped');

// --- wiring -------------------------------------------------------------
$front  = (string) file_get_contents(__DIR__ . '/../front/commandgroups.php');
$config = (string) file_get_contents(__DIR__ . '/../inc/config.class.php');
check(str_contains($front, 'Session::checkRight(PluginIntegrasipamanProfile::RIGHT_CONFIG, UPDATE);'),
      'the endpoint needs the config UPDATE right');
check(str_contains($front, 'PluginIntegrasipamanConnection::visible(true)[(int) ($_GET[\'connection_id\'] ?? 0)]'),
      'the endpoint only serves a connection the admin may see (entity-checked)');
check(!preg_match('/Config::setConfigurationValues|saveRules|->update\(|->add\(/', $front),
      'the endpoint stores nothing: the operator saves the form');
// 4.16.2: every reply is encoded with JSON_HEX_* (no raw < > & ' " in the JSON), written out in the call.
preg_match_all('/echo json_encode\(.*?\);/s', $front, $_enc);
check(count($_enc[0]) === 3 && count(array_filter($_enc[0], fn($e) => str_contains($e, 'JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT'))) === 3,
      'all three JSON replies use JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT');
check(str_contains($config, "\$key === 'jumpserver_command_categories' && \$connection !== null && \$canedit"),
      'the button is shown only for a saved connection, to someone who may edit');
check(str_contains($config, "box.value.replace(/[\\r\\n]+\$/, '')"),
      'appending keeps a significant trailing space on the last line ("su ")');

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
