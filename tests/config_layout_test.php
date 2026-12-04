<?php
// Standalone. Run: C:\php\php.exe glpi/plugins/integrasipaman/tests/config_layout_test.php
//
// v3.8.1 regrouped the Setup page into section cards. A layout change moves
// every field, and a field that falls out of showFormConfig() fails silently:
// the POST has no such key, `?? ''` yields '', and the save writes an empty
// string over the stored value. So the first half of this file requires every
// key the save controller persists to still be rendered on the page.
//
// The second half pins the layout itself: six cards, the jump bar that links
// to them, and a sticky action bar whose Re-evaluate button reaches its own
// form through the HTML5 form= attribute (forms cannot nest).
error_reporting(E_ALL & ~E_DEPRECATED);

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }

$config_src = (string) file_get_contents(__DIR__ . '/../inc/config.class.php');
$form_src   = (string) file_get_contents(__DIR__ . '/../front/config.form.php');

// Bounded to showFormConfig(), not the whole file: every key also appears in
// CONFIG_DEFAULTS, so a whole-file search says "rendered" about a default.
$at   = strpos($config_src, 'public function showFormConfig(');
$body = $at === false ? '' : substr($config_src, $at);
check(strlen($body) > 2000, 'showFormConfig() was located, so the checks below are not vacuous');

// --- every persisted key is rendered -----------------------------------
// Two lists since v3.11.0: the settings that go to glpi_configs, and the
// connection fields that go to the connection row. Both must be on the form.
preg_match('/\$config_values\s*=\s*\[(.*?)\];/s', $form_src, $m);
// 4.4.0: the rule lists left $config_values for $rule_values (they are per connection).
preg_match('/\$rule_values\s*=\s*\[(.*?)\];/s', $form_src, $rm);
$m[1] = ($m[1] ?? '') . ($rm[1] ?? '');
preg_match('/foreach \(\[(.*?)\] as \$field => \$value\)/s', $form_src, $cm);
check(isset($cm[1]), 'the connection field list in the save controller was located');
preg_match_all("/'([a-z_]+)'\s*=>/", ($m[1] ?? '') . ($cm[1] ?? ''), $km);
$keys = $km[1] ?? [];
check(count($keys) >= 25, 'the save array was parsed (' . count($keys) . ' keys)');

// Matched on the call that emits the field's NAME, not on the quoted key: the
// key also appears as the field's id and label for=, so a loose search still
// passes with the input itself renamed or deleted.
// 4.16.0-rc6: jumpserver_url is posted as three parts (WAF, Attack ID
// 20000008); its host field stands for it here. tests/urlparts_test.php
// checks all three parts and the rebuild in the save controller.
$rendered_as = ['jumpserver_url' => 'jumpserver_url_address'];
foreach ($keys as $key) {
    $q = preg_quote($rendered_as[$key] ?? $key, '/');
    check(preg_match("/(Html::input|Dropdown::showFromArray)\(\s*'$q'/", $body) === 1
          || str_contains($body, 'name="' . $key . '"')
          || preg_match("/^\s*'$q'\s*=>\s*\[__\(/m", $body) === 1,   // the textarea loop
          "persisted key '$key' is still rendered as a form field on the Setup page");
}

// --- the section cards --------------------------------------------------
$sections = ['connection', 'pbi', 'terminal', 'risk', 'correlation', 'provisioning'];
preg_match_all("/'(connection|pbi|terminal|risk|correlation|provisioning)'\s*=>\s*\[/", $body, $sm);
check(array_values(array_unique($sm[1] ?? [])) === $sections,
      'the six sections are declared once each, in page order (got '
    . implode(',', array_unique($sm[1] ?? [])) . ')');
check(str_contains($body, "'integrasipaman-sec-' . \$"),
      'each card and its jump link share one generated id, so a link cannot point at nothing');
check(substr_count($body, 'self::openSection(') === count($sections),
      'every section is opened through the one card helper');
check(substr_count($body, 'self::closeSection(') === count($sections),
      'and closed through its counterpart, so no card is left open');

// --- one form, sticky actions -------------------------------------------
// Counted as a statement: the comments in showFormConfig() name it too.
check(substr_count($body, "Html::closeForm();") === 2,
      'still exactly two forms: the settings form and the separate Re-evaluate form');
check(preg_match('/id="integrasipaman-reeval-form"/', $body) === 1
      && preg_match('/form="integrasipaman-reeval-form"/', $body) === 1,
      'the Re-evaluate button in the action bar targets its own form by id');
check(str_contains($body, 'integrasipaman-actions'),
      'the action bar is rendered');
check(preg_match('/if\s*\(\$canedit\)\s*\{[^}]*integrasipaman-actions/s', $body) === 1,
      'the action bar is only rendered for users who may save');

// --- v3.8.2: tabs, like opmanager's Setup ------------------------------
check(str_contains($body, 'nav nav-tabs') && str_contains($body, 'data-bs-toggle="tab"'),
      'the sections are Bootstrap tabs');
check(str_contains($body, 'tab-pane'),
      'each section renders as a tab pane');
check(!str_contains($body, 'position:sticky'),
      'the v3.8.1 sticky bar is gone (tabs keep the page short)');
// Access Key ID / Secret / Org ID are `required`. With the Connection tab
// hidden, the browser refuses the submit and cannot show its bubble on a
// hidden control - Save looks dead. The invalid listener opens the tab.
check(preg_match("/addEventListener\(\s*'invalid'/", $body) === 1,
      'an invalid field in a hidden tab opens that tab instead of a silent no-op Save');
check(str_contains($body, 'sessionStorage'),
      'the last opened tab is restored after Save, as on opmanager');

// v4.5.0: the one-shot session-join back-fill must be reachable from the
// page. It shipped reachable only by typing its URL, which is how a tool
// quietly stops existing - the terminal back-fill next to it has been in
// that state for versions.
check(str_contains($config_src, 'front/backfilljoins.php'),
      'the session-join back-fill is linked from Setup, not URL-only');
// Guarded by $defaults_mode: in that mode no single connection is being
// edited, so a back-fill button would have nothing to act on. Checked by
// looking at the statement that builds the link, not at its whitespace.
$link_at  = strpos($config_src, 'front/backfilljoins.php');
$guard_at = strrpos(substr($config_src, 0, $link_at), '$defaults_mode');
check($guard_at !== false && ($link_at - $guard_at) < 400,
      'and it is hidden while editing defaults, where there is no one connection to back-fill');

// v4.5.1: the TERMINAL back-fill gets a way in as well. It had been URL-only
// since it was written, which is how the session-join one came to be built
// the same way without anyone noticing.
check(str_contains($config_src, 'front/backfill.php'),
      'the terminal back-fill is linked from Setup, not URL-only');

// And the page is now drivable: a month picker instead of a hand-typed query
// string. The list is built from the retention window, because a month
// outside it would be deleted by the next prune - an impossible choice is
// better left unofferable than validated after the fact.
$backfill_src = (string) file_get_contents(__DIR__ . '/../front/backfill.php');
check(str_contains($backfill_src, '<select class="form-select" id="bf-month" name="month">'),
      'the month is picked from a list');
check(str_contains($backfill_src, '$oldest_allowed') && str_contains($backfill_src, '$newest_allowed'),
      'and the list is bounded by the retention window');
check(!str_contains($backfill_src, 'Add ?month=YYYY-MM'),
      'the "type a query string" instruction is gone');
check(strpos($backfill_src, '</form>') < strpos($backfill_src, "if (\$month === '')"),
      'the form renders on every branch, so the next month is one click away after a run');

// --- 4.16.0-rc2: one production picker, not two -------------------------
// With IP Addressing active the "Production IP ranges" picker is the source;
// the core IPNetwork picker is hidden unless it still holds networks (it must
// stay visible to be cleared - a hidden field posts nothing and saves '').
check(preg_match('/\$show_ipnet\s*=\s*!Plugin::isPluginActive\(\'addressing\'\)\s*\|\|\s*trim\(\(string\) \(\$config_values\[\'correlation_production_ipnetworks\'\]/', $body) === 1,
      'the IPNetwork picker shows only without IP Addressing or with a saved value');
$guard = strpos($body, 'if ($show_ipnet) {');
$pick  = strpos($body, "Dropdown::showFromArray('correlation_production_ipnetworks'");
check($guard !== false && $pick !== false && $guard < $pick && $pick - $guard < 1500,
      'the IPNetwork picker is rendered inside that guard');
check(str_contains($body, "(\$show_ipnet ? 'col-md-6' : 'col-12')"),
      'Admin groups takes the full row when the IPNetwork picker is hidden');

// --- 4.16.0-rc3: Risk Rules fallback ranges -----------------------------
// Three pickers of their own on the Risk Rules card, shown with IP Addressing
// active; the prefix boxes hide only while empty (they must stay clearable).
$risk_at  = strpos($body, "self::openSection('risk'");
$corr_at  = strpos($body, "self::openSection(\n            'correlation'");
$corr_at  = $corr_at === false ? strpos($body, "'correlation',", (int) $risk_at) : $corr_at;
$risk_src = ($risk_at !== false && $corr_at !== false) ? substr($body, $risk_at, $corr_at - $risk_at) : '';
foreach (['jumpserver_production_addressings', 'jumpserver_staging_addressings', 'jumpserver_development_addressings'] as $k) {
    check(preg_match("/^\s*'$k'\s*=>\s*\[__\(/m", $risk_src) === 1, "the $k picker is on the Risk Rules card");
}
check(str_contains($risk_src, "&& \$addressing_active) {") && str_contains($risk_src, 'Dropdown::showFromArray($rkey, $addressing_ranges'),
      'the Risk Rules pickers render only with IP Addressing active');
check(str_contains($risk_src, "if (\$is_prefix_box && \$addressing_active && trim((string) (\$config_values[\$key] ?? '')) === '') {"),
      'a prefix box hides only with IP Addressing active and while empty');
check(str_contains($form_src, "if (!Plugin::isPluginActive('addressing')) {")
      && str_contains($form_src, "unset(\n            \$rule_values['jumpserver_production_addressings']"),
      'without IP Addressing the save keeps the stored ranges (the pickers were not on the page)');
check(str_contains($form_src, '$current_rules = PluginIntegrasipamanRuleSettings::forConnection($connection);'),
      'a connection keeping its own rules keeps its ranges too (mapToStore drops absent keys)');
echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
