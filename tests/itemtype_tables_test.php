<?php
// Standalone. Run: php glpi/plugins/integrasipaman/tests/itemtype_tables_test.php
//
// 4.15.6: GLPI 11.0.13 stopped mapping a table back to its itemtype when the
// class overrides getTable() with a table other than the one derived from the
// class name. All list pages here then failed with "getClassForItemtype():
// Argument #1 ($itemtype) must be of type string, null given". setup.php now
// registers the mapping itself from PLUGIN_INTEGRASIPAMAN_ITEMTYPE_TABLES.
//
// What can go wrong quietly, and is pinned here:
//   - a table name in that list that differs from what the class returns:
//     the page then fails on 11.0.13 exactly as before, with no other sign;
//   - a new class with its own getTable() that is left out of the list;
//   - plugin_init no longer calling the registration;
//   - the registration filling only one of core's two lookup arrays.

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }

$root = dirname(__DIR__);
require $root . '/setup.php';

/** Table a class file's getTable() returns, read from its source. */
function table_of_file(string $file): ?string
{
    $src = file_get_contents($file);
    if (!preg_match('/function getTable\([^)]*\)[^{]*\{\s*return\s+([^;]+);/', $src, $m)) {
        return null;
    }
    $expr = trim($m[1]);
    if (preg_match("/^'([^']+)'$/", $expr, $s)) {
        return $s[1];
    }
    if (preg_match('/^(self|static|\w+)::(\w+)$/', $expr, $c)) {
        $owner = in_array($c[1], ['self', 'static'], true)
            ? $src
            : (string) @file_get_contents(dirname($file) . '/' . strtolower(preg_replace('/^PluginIntegrasipaman/', '', $c[1])) . '.class.php');
        if (preg_match('/const\s+' . preg_quote($c[2], '/') . "\s*=\s*'([^']+)'/", $owner, $k)) {
            return $k[1];
        }
    }
    return null;
}

// 1. Every class with its own getTable() is listed, with the same table.
$found = [];
foreach (glob($root . '/inc/*.class.php') as $file) {
    $src = file_get_contents($file);
    if (!preg_match('/function getTable\(/', $src)) {
        continue;
    }
    if (!preg_match('/^\s*(?:final\s+)?class\s+(\w+)/m', $src, $m)) {
        continue;
    }
    $found[$m[1]] = table_of_file($file);
}
check(count($found) === count(PLUGIN_INTEGRASIPAMAN_ITEMTYPE_TABLES),
    'as many classes override getTable() (' . count($found) . ') as are listed (' . count(PLUGIN_INTEGRASIPAMAN_ITEMTYPE_TABLES) . ')');
foreach ($found as $class => $table) {
    check(isset(PLUGIN_INTEGRASIPAMAN_ITEMTYPE_TABLES[$class]), "$class is listed");
    check($table !== null && (PLUGIN_INTEGRASIPAMAN_ITEMTYPE_TABLES[$class] ?? null) === $table,
        "$class: listed table equals getTable() (" . var_export($table, true) . ')');
}

// 2. The registration fills both of core's lookup arrays.
$GLOBALS['CFG_GLPI'] = ['glpiitemtypetables' => [], 'glpitablesitemtype' => []];
plugin_integrasipaman_register_itemtype_tables();
$ok_fwd = $ok_back = true;
foreach (PLUGIN_INTEGRASIPAMAN_ITEMTYPE_TABLES as $class => $table) {
    $ok_fwd  = $ok_fwd && ($GLOBALS['CFG_GLPI']['glpiitemtypetables'][$table] ?? null) === $class;
    $ok_back = $ok_back && ($GLOBALS['CFG_GLPI']['glpitablesitemtype'][$class] ?? null) === $table;
}
check($ok_fwd, 'table -> itemtype registered for every listed class');
check($ok_back, 'itemtype -> table registered for every listed class');

// 3. plugin_init calls it, inside the active-plugin block.
$setup = file_get_contents($root . '/setup.php');
$init  = substr($setup, strpos($setup, 'function plugin_init_integrasipaman('));
$active = strpos($init, "Plugin::isPluginActive('integrasipaman')");
$call   = strpos($init, 'plugin_integrasipaman_register_itemtype_tables();');
check($active !== false && $call !== false && $call > $active, 'plugin_init calls the registration after the isPluginActive() check');

// 4. Registering loads no class file (names are literals, not Class::TABLE).
$list_src = substr($setup, strpos($setup, 'const PLUGIN_INTEGRASIPAMAN_ITEMTYPE_TABLES'));
$list_src = substr($list_src, 0, strpos($list_src, '];'));
check(strpos($list_src, '::') === false, 'the list holds literal names only');

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAIL\n";
exit($fails === 0 ? 0 : 1);
