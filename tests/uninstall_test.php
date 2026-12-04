<?php
// Standalone. Run: php glpi/plugins/integrasipaman/tests/uninstall_test.php
//
// 4.16.1: uninstall removes everything the plugin owns (CHARTER §7): tables,
// rights, crons, display preferences and configuration. Until 4.16.0 it kept
// 18 tables of pulled history; the owner chose the CHARTER (2026-12-04).
error_reporting(E_ALL & ~E_DEPRECATED);

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }

$dir  = __DIR__ . '/..';
$hook = (string) file_get_contents("$dir/hook.php");
check(preg_match('/function plugin_integrasipaman_uninstall\(\): bool\s*\{(.*?)\n\}/s', $hook, $m) === 1, 'the uninstall function is found');
$body = $m[1] ?? '';

// Every plugin table named anywhere in the code is in the drop list.
$src = $hook . file_get_contents("$dir/setup.php");
foreach (glob("$dir/inc/*.php") as $f) { $src .= file_get_contents($f); }
preg_match_all('/glpi_plugin_jumpserver_\w+/', $src, $all);
$known = array_values(array_unique($all[0]));
sort($known);
preg_match('/\$tables = \[(.*?)\];/s', $body, $t);
preg_match_all("/'(glpi_plugin_jumpserver_\w+)'/", $t[1] ?? '', $listed);
$dropped = $listed[1];
sort($dropped);
check(count($known) >= 19, 'the code names at least the 19 tables of 4.16.0 (' . count($known) . ')');
check($dropped === $known, 'uninstall drops exactly the tables the code uses'
      . (($d = array_diff($known, $dropped)) ? ' - missing: ' . implode(', ', $d) : ''));
check(preg_match('/foreach \(\$tables as \$table\) \{\s*\$DB->doQuery\(\'DROP TABLE IF EXISTS `\' \. \$table \. \'`\'\);/', $body) === 1,
      'each listed table is dropped');
check(!str_contains($body, 'NOT dropped'), 'no table is kept any more');

// Every registered automatic action is removed. CronTask::Unregister() takes
// the plugin NAME and matches itemtype LIKE 'Plugin<name>%' (case-insensitive),
// so every cron class must start with 'PluginIntegrasipaman'.
preg_match_all("/CronTask::Register\(\s*'(\w+)'/", $hook, $reg);
$registered = array_values(array_unique($reg[1]));
check(count($registered) === 4, 'four cron classes are registered (' . implode(', ', $registered) . ')');
check(array_filter($registered, fn ($c) => stripos($c, 'Pluginintegrasipaman') !== 0) === [],
      "every cron class matches Unregister('integrasipaman')");
check(str_contains($body, "CronTask::Unregister('integrasipaman');"), 'uninstall unregisters by plugin name');
check(preg_match("/CronTask::Unregister\('Plugin/", $body) === 0, 'no class name is passed to Unregister (it would match nothing)');

// Rights, configuration, display preferences.
check(str_contains($body, 'PluginIntegrasipamanProfile::dropRights();'), 'the rights are removed');
check(str_contains($body, "\$DB->delete('glpi_configs', ['context' => [PluginIntegrasipamanConfig::CONFIG_CONTEXT, 'plugin:integrasipaman']]);"),
      'both configuration contexts are removed whole');
check(str_contains($body, "\$DB->delete('glpi_displaypreferences', ['itemtype' => ['LIKE', 'PluginIntegrasipaman%']]);"),
      'the display preferences of the plugin itemtypes are removed');
preg_match_all("/'itemtype'\s*=>\s*\\\$dp_itemtype|'(PluginIntegrasipaman\w+)'\s*=>\s*\[\d/", $hook, $dp);
check(array_filter($dp[1]) !== [] && array_reduce(array_filter($dp[1]), fn ($ok, $it) => $ok && str_starts_with($it, 'PluginIntegrasipaman'), true),
      'the display preferences install writes are covered by that pattern');

// The README says the same.
$readme = (string) file_get_contents("$dir/README.md");
check(str_contains($readme, 'Uninstall removes all these tables'), 'README states that uninstall removes the tables');

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
