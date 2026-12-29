<?php
// Standalone. Run: C:\php\php.exe glpi/plugins/integrasipaman/tests/adminreview_test.php
//
// 4.17.0: Admin users review. build() is pure: it turns the user map, the
// fallback list, the JumpServer user pull and the activity into one row per
// admin with flags and the review state. What goes wrong quietly, pinned here:
//   - a fallback line nobody has used yet is left out, although RiskEval
//     would still lower that user's commands the day they appear;
//   - a failed or old user pull makes every admin "Not in JumpServer";
//   - the login match is case-sensitive, or misses a space before the bracket;
//   - a non-admin map row (or a manual "not admin" override) is listed;
//   - a decision older than the period still counts as reviewed;
//   - "change" or "remove" is stored without a comment;
//   - the hex decoding accepts something that is not UTF-8 text.
// All names are fictitious.
error_reporting(E_ALL & ~E_DEPRECATED);
define('GLPI_ROOT', __DIR__);
function __($s, $d = null) { return $s; }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $e = null) { return strlen(utf8_decode((string) $s)); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $o, $l = null, $e = null) { return $l === null ? substr((string) $s, $o) : substr((string) $s, $o, $l); } }
date_default_timezone_set('UTC');

require __DIR__ . '/../inc/adminreview.class.php';

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }
$A = 'PluginIntegrasipamanAdminReview';

$now      = '2026-12-29 10:00:00';
$settings = $A::settings([]);

// --- settings -------------------------------------------------------------------
check($settings['idle_days'] === 90 && $settings['period_days'] === 90, 'defaults: 90 days idle, review every 90 days');
check($settings['roles'] === ['systemadmin', 'system administrator'], 'default roles: the built-in system admin role, lower-cased');
$s = $A::settings([$A::KEY_IDLE_DAYS => '0', $A::KEY_PERIOD_DAYS => 'abc', $A::KEY_ROLES => "Ops Admin,\n ops admin ,Auditor"]);
check($s['idle_days'] === 1 && $s['period_days'] === 90, 'days are clamped to 1..3650; a non-number falls back to the default');
check($s['roles'] === ['ops admin', 'auditor'], 'roles split on commas and new lines, trimmed, unique');
check($A::tidyRoles("Ops Admin,\n ops admin ,Auditor") === 'Ops Admin, Auditor', 'roles are stored as typed: first spelling kept, one ", " between');

// --- parsing ----------------------------------------------------------------------
check($A::loginOf('Alice Example(alice)') === 'alice', 'login is the text in the trailing brackets');
check($A::loginOf('Alice Example ( alice ) ') === 'alice', 'spaces around the login and after the bracket are ignored');
check($A::loginOf('alice') === '', 'no brackets: no login');
$lines = $A::fallbackLines("# admins\n\nAlice Example(alice)\n  Bob Sample(bob)  \nAlice Example(alice)\nA. Example(ALICE)\n");
check($lines === ['Alice Example(alice)', 'Bob Sample(bob)', 'A. Example(ALICE)'], 'fallback lines: trimmed, comments and blanks skipped, exact duplicates collapsed');
check($A::duplicateLogins($lines) === ['alice' => true], 'two spellings of one login are a duplicate, case-insensitively');

// --- decisions -----------------------------------------------------------------------
check($A::validateDecision('approved', '') === '', 'approved needs no comment');
check($A::validateDecision('change', '  ') !== '', 'change without a comment is refused');
check($A::validateDecision('remove', '') !== '', 'remove without a comment is refused');
check($A::validateDecision('remove', 'left the team') === '', 'remove with a comment is accepted');
check($A::validateDecision('delete', 'x') !== '', 'an unknown decision is refused');
check($A::validateDecision('change', str_repeat('x', $A::COMMENT_MAX + 1)) !== '', 'a comment over the limit is refused');
check($A::fromHex(bin2hex('rm -rf / (ticket 12)')) === 'rm -rf / (ticket 12)', 'hex decodes back to the text');
check($A::fromHex('') === '', 'empty hex is an empty text');
check($A::fromHex('abc') === null && $A::fromHex('zz') === null, 'odd length or non-hex is refused');
check($A::fromHex(bin2hex("\xff\xfe")) === null, 'bytes that are not UTF-8 are refused');
check($A::fromHex(['x']) === null, 'an array is refused');

// --- rows ------------------------------------------------------------------------------
function data(array $over = []): array
{
    return $over + [
        'map' => [
            ['id' => 1, 'jms_user' => 'Alice Example(alice)', 'parsed_login' => 'alice', 'users_id' => 11, 'is_admin' => 1, 'resolve_method' => 'group', 'is_manual' => 0, 'note' => ''],
            ['id' => 2, 'jms_user' => 'Bob Sample(bob)', 'parsed_login' => 'bob', 'users_id' => 0, 'is_admin' => 1, 'resolve_method' => 'name_fallback', 'is_manual' => 0, 'note' => ''],
            ['id' => 3, 'jms_user' => 'Carol Demo(carol)', 'parsed_login' => 'carol', 'users_id' => 13, 'is_admin' => 1, 'resolve_method' => 'login', 'is_manual' => 1, 'note' => 'on-call'],
            ['id' => 4, 'jms_user' => 'Dan Plain(dan)', 'parsed_login' => 'dan', 'users_id' => 14, 'is_admin' => 0, 'resolve_method' => 'login', 'is_manual' => 0, 'note' => ''],
            // A manual "not admin" override of a fallback line: not listed.
            ['id' => 5, 'jms_user' => 'Eve Test(eve)', 'parsed_login' => 'eve', 'users_id' => 0, 'is_admin' => 0, 'resolve_method' => 'login', 'is_manual' => 1, 'note' => ''],
        ],
        'fallback'   => "Bob Sample(bob)\nEve Test(eve)\nFrank Unused(frank)\n",
        'groups'     => [11 => ['Root > Sysadmins']],
        'glpi_users' => [11 => ['name' => 'alice', 'is_active' => 1, 'is_deleted' => 0], 13 => ['name' => 'carol', 'is_active' => 0, 'is_deleted' => 0]],
        'jms'        => [
            'alice' => ['username' => 'Alice', 'system_role' => 'SystemAdmin', 'is_active' => 1, 'date_expired' => ''],
            'bob'   => ['username' => 'bob', 'system_role' => 'User', 'is_active' => 0, 'date_expired' => '2026-12-01 00:00:00'],
            'carol' => ['username' => 'carol', 'system_role' => 'User, System administrator', 'is_active' => 1, 'date_expired' => '2037-01-01 00:00:00'],
        ],
        'pull_date'    => '2026-12-29 02:00:00',
        'last_session' => ['Alice Example(alice)' => '2026-12-20 08:00:00', 'Bob Sample(bob)' => '2026-06-01 08:00:00'],
        'last_command' => ['Alice Example(alice)' => '2026-12-21 08:00:00', 'Carol Demo(carol)' => '2026-12-28 08:00:00'],
        'lowered'      => ['Alice Example(alice)' => 4],
        'decisions'    => [
            'Alice Example(alice)' => ['decision' => 'approved', 'comment' => '', 'date_creation' => '2026-12-01 09:00:00', 'reviewer' => 'auditor'],
            'Bob Sample(bob)'      => ['decision' => 'approved', 'comment' => '', 'date_creation' => '2026-08-01 09:00:00', 'reviewer' => 'auditor'],
        ],
    ];
}
function byUser(array $rows): array { $o = []; foreach ($rows as $r) { $o[$r['jms_user']] = $r; } return $o; }

$r = $A::build(data(), $settings, $now);
$rows = byUser($r['rows']);
check(array_keys($rows) == array_keys(array_flip(['Alice Example(alice)', 'Bob Sample(bob)', 'Carol Demo(carol)', 'Frank Unused(frank)']))
      || count($rows) === 4, 'four admins: group, fallback, manual, and the unused fallback line');
check(isset($rows['Frank Unused(frank)']) && !isset($rows['Dan Plain(dan)']) && !isset($rows['Eve Test(eve)']),
      'a non-admin row and a manual "not admin" override of a fallback line are not listed; an unused fallback line is');
check($r['pull_fresh'] === true, 'a pull from today is fresh');

$a = $rows['Alice Example(alice)'];
check($a['source'] === 'group' && $a['groups'] === ['Root > Sysadmins'], 'group source carries the group name');
check($a['jms_present'] === true && $a['jms_role'] === 'SystemAdmin', 'login matched case-insensitively to the JumpServer account (Alice vs alice)');
check($a['flags'] === [], 'an active, recent, JumpServer-admin group member has no flag');
check($a['lowered'] === 4 && $a['last_activity'] === '2026-12-21 08:00:00', 'lowered count and the latest of session and command');
check($a['due'] === false, 'a decision 28 days old is within the 90-day period');

$b = $rows['Bob Sample(bob)'];
check(in_array('jumpserver_disabled', $b['flags'], true) && in_array('jumpserver_expired', $b['flags'], true), 'disabled and expired in JumpServer are flagged');
check(in_array('idle', $b['flags'], true), 'no activity for over 90 days is flagged');
check(in_array('not_jumpserver_admin', $b['flags'], true), 'a JumpServer role list without an admin role is flagged');
check($b['due'] === true, 'a decision 150 days old is due again');

$c = $rows['Carol Demo(carol)'];
check($c['source'] === 'manual' && in_array('manual', $c['flags'], true), 'a manual row is flagged for its reason to be confirmed');
check(in_array('glpi_inactive', $c['flags'], true), 'an inactive GLPI user is flagged');
check(!in_array('not_jumpserver_admin', $c['flags'], true), 'one admin role among several is enough');
check(!in_array('jumpserver_expired', $c['flags'], true), 'an expiry date in the future is not expired');
check($c['due'] === true && $c['decision'] === null, 'never reviewed: due');

$f = $rows['Frank Unused(frank)'];
check(in_array('fallback_never_seen', $f['flags'], true) && !in_array('idle', $f['flags'], true), 'an unused fallback line is "never seen", not also "idle"');
check(in_array('not_in_jumpserver', $f['flags'], true) && $f['jms_present'] === false, 'with a fresh pull, a login JumpServer does not have is flagged');

check($r['reviewed'] === 1 && $r['total'] === 4, 'progress: 1 of 4 reviewed in the period');
check($r['rows'][count($r['rows']) - 1]['jms_user'] === 'Alice Example(alice)', 'flagged rows first: the clean row is last');

// --- an old or failed pull never makes everyone "not in JumpServer" -------------------
$r2 = $A::build(data(['pull_date' => '2026-12-20 02:00:00']), $settings, $now);
$none = true;
foreach ($r2['rows'] as $row) {
    foreach (['not_in_jumpserver', 'jumpserver_disabled', 'jumpserver_expired', 'not_jumpserver_admin'] as $flag) {
        if (in_array($flag, $row['flags'], true)) { $none = false; }
    }
    if ($row['jms_present'] !== null) { $none = false; }
}
check($r2['pull_fresh'] === false && $none, 'a pull older than 2 days turns every JumpServer check off and says "unknown"');
$r3 = $A::build(data(['jms' => []]), $settings, $now);
check($r3['pull_fresh'] === false, 'an empty user list is not trusted either');

// --- duplicate fallback lines ------------------------------------------------------------
$r4 = byUser($A::build(data(['fallback' => "Bob Sample(bob)\nRobert Sample(BOB)\n"]), $settings, $now)['rows']);
check(in_array('fallback_duplicate', $r4['Bob Sample(bob)']['flags'], true)
      && in_array('fallback_duplicate', $r4['Robert Sample(BOB)']['flags'], true), 'both spellings of a duplicated login are flagged');
check(!in_array('fallback_duplicate', $r4['Alice Example(alice)']['flags'], true), 'a group admin is never a fallback duplicate');

// --- empty roles setting: the JumpServer role check is off -------------------------------
$r5 = byUser($A::build(data(), $A::settings([$A::KEY_ROLES => ' , ']), $now)['rows']);
check(!in_array('not_jumpserver_admin', $r5['Bob Sample(bob)']['flags'], true), 'no admin role names: the role check is off');

// --- schema and wiring, read as text -----------------------------------------------------
$hook = (string) file_get_contents(__DIR__ . '/../hook.php');
check(str_contains($hook, "'glpi_plugin_jumpserver_adminreviews'") && str_contains($hook, '$adminreviews_table = \'glpi_plugin_jumpserver_adminreviews\''),
      'hook.php creates the decisions table and uninstall drops it');
foreach (['is_active', 'last_login', 'date_expired'] as $col) {
    check(preg_match("/'$col'\s+=> \"/", $hook) === 1, "an upgrade adds jmsusers.$col");
}
$page = (string) file_get_contents(__DIR__ . '/../front/adminreview.php');
check(str_contains($page, 'Session::checkRight(PluginIntegrasipamanProfile::RIGHT_REPORT, READ)'), 'the page needs the report right');
check(preg_match('/isset\(\$_POST\[\'decide\'\]\)\) \{\s*Session::checkRight\(PluginIntegrasipamanProfile::RIGHT_CONFIG, UPDATE\)/', $page) === 1,
      'a decision needs the configuration right (UPDATE)');
check(str_contains($page, "jms_user__hex") && str_contains($page, "comment__hex") && !preg_match('/name="jms_user"/', $page),
      'the JumpServer user and the comment are posted hex-encoded only');
check(substr_count($page, 'Html::closeForm()') === 2, 'both POST forms close with Html::closeForm() (CSRF token)');

echo "\n" . ($fails === 0 ? 'ALL PASS' : "$fails FAILED") . "\n";
exit($fails === 0 ? 0 : 1);
