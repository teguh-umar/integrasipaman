<?php
// Standalone. Run: C:\php\php.exe glpi/plugins/integrasipaman/tests/vaultexport_test.php
//
// 4.18.0: vault export for grcmanager's Privileged accounts page. What goes
// wrong quietly, pinned here:
//   - a header grcmanager does not recognise (the column is then ignored) or
//     one it refuses as a secret column (the whole file is then refused);
//   - the account pull stores a field it was not asked to keep (a secret);
//   - an expired or inactive rule still makes someone a holder;
//   - @ALL / @USER / a listed account are matched wrongly;
//   - a user without an email is sent (grcmanager drops the row silently);
//   - the new table is not dropped at uninstall.
// All names and addresses are fictitious (example.org, documentation IPs).
error_reporting(E_ALL & ~E_DEPRECATED);
define('GLPI_ROOT', __DIR__);
function __($s, $d = null) { return $s; }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $e = null) { return strlen(utf8_decode((string) $s)); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $o, $l = null, $e = null) { return $l === null ? substr((string) $s, $o) : substr((string) $s, $o, $l); } }
date_default_timezone_set('UTC');

$GLOBALS['API_PAGES'] = [];
$GLOBALS['API_FAIL']  = false;
$GLOBALS['API_ASKED'] = [];

class PluginIntegrasipamanJmsApi
{
    public static function signedGet($path, $base, $kid, $secret, $org) { return []; }

    public static function signedGetEach($path, $base, $kid, $secret, $org, $on_page, $page_size = 100, $max_pages = 100)
    {
        $GLOBALS['API_ASKED'][] = [$path, $page_size];
        if ($GLOBALS['API_FAIL']) {
            return false;
        }
        foreach ($GLOBALS['API_PAGES'] as $page) {
            $on_page($page);
        }
        return true;
    }
}

class FakeDB
{
    public array $seen = [];
    public function quoteName($n) { return "`$n`"; }
    public function request($q) { $this->seen[] = $q; return new ArrayIterator([]); }
    public function delete($table, $where) { $this->seen[] = ['DELETE' => $table, 'w' => $where]; return true; }
    public function insert($table, $row) { $this->seen[] = ['INSERT' => $table, 'r' => $row]; return true; }
}

class CronTask
{
    public array $logs = [];
    public function log($msg) { $this->logs[] = $msg; }
}

require __DIR__ . '/../inc/vaultexport.class.php';

PluginIntegrasipamanConnection::setCurrent([
    'id' => 4, 'entities_id' => 6, 'is_recursive' => 1,
    'url' => 'https://x', 'access_key_id' => 'k', 'access_key_secret' => 's', 'org_id' => 'o',
]);

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }
$V = 'PluginIntegrasipamanVaultExport';
$E = 'PluginIntegrasipamanEntitlement';

// --- headers: what grcmanager's import recognises (PrivilegedVaultRules, 2.12x) ---
$norm = static fn (string $h): string => (string) preg_replace('/[^a-z0-9]/', '', strtolower($h));
$member_aliases = ['id', 'email', 'name', 'role', 'status', 'collections', 'mfa'];
$item_aliases   = ['id', 'name', 'collection', 'username', 'address', 'datechanged', 'created', 'holders'];
check(array_map($norm, $V::MEMBER_COLUMNS) === $member_aliases, 'member headers normalise to grcmanager member aliases');
check(array_map($norm, $V::ITEM_COLUMNS) === $item_aliases, 'item headers normalise to grcmanager item aliases');
$secret_words = '/password|passwd|motdepasse|secret|totp|otp|token|apikey|privatekey/';
$secret_heads = ['notes', 'note', 'fields', 'customfields', 'privatekey', 'sshkey', 'passphrase', 'pin', 'cvv', 'code', 'cardnumber', 'number'];
$bad = [];
foreach (array_merge($V::MEMBER_COLUMNS, $V::ITEM_COLUMNS) as $h) {
    if (preg_match($secret_words, $norm($h)) || in_array($norm($h), $secret_heads, true)) {
        $bad[] = $h;
    }
}
check($bad === [], 'no header looks like a secret column to grcmanager (' . implode(', ', $bad) . ')');

// --- ruleAllows -------------------------------------------------------------------
check($V::ruleAllows('@ALL', 'root', 'root', 'alice'), '@ALL allows any account');
check($V::ruleAllows('@SPEC, root', 'root', 'root', 'alice'), 'a listed username is allowed');
check($V::ruleAllows('Root account', 'root account', 'root', 'alice'), 'a listed account name is allowed, case-insensitive');
check(!$V::ruleAllows('@SPEC, admin', 'root', 'root', 'alice'), 'an account not listed is refused');
check($V::ruleAllows('@USER', 'alice', 'alice', 'Alice'), '@USER allows the account named as the person');
check(!$V::ruleAllows('@USER', 'root', 'root', 'alice'), '@USER does not allow another account');
check(!$V::ruleAllows('@INPUT, @ANON', 'root', 'root', 'alice'), '@INPUT and @ANON name no stored account');
check(!$V::ruleAllows('', 'root', 'root', 'alice'), 'an empty list allows nothing');

// --- small helpers --------------------------------------------------------------------
check($V::mfaCell(-1) === '' && $V::mfaCell(0) === 'false' && $V::mfaCell(1) === 'true' && $V::mfaCell(2) === 'true', 'MFA cell: unknown, off, on, forced');
check($V::utc('2026-12-01 08:00:00') === '2026-12-01T08:00:00Z' && $V::utc(null) === '' && $V::utc('') === '', 'dates go out as UTC ISO 8601');
check($E::mfaLevel(['value' => 2, 'label' => 'Force enable']) === 2 && $E::mfaLevel(0) === 0 && $E::mfaLevel('1') === 1
    && $E::mfaLevel(null) === -1 && $E::mfaLevel('x') === -1 && $E::mfaLevel(true) === 1, 'mfaLevel reads an int or {value}, -1 otherwise');

// --- members ----------------------------------------------------------------------------
$now   = '2026-12-30 10:00:00';
$users = [
    ['jms_id' => 'U1', 'username' => 'alice', 'name' => 'Alice Example', 'email' => 'alice@example.org', 'system_role' => 'System Admin', 'is_active' => 1, 'date_expired' => null, 'mfa_level' => 0],
    ['jms_id' => 'U2', 'username' => 'bob', 'name' => 'Bob Example', 'email' => 'bob@example.org', 'system_role' => 'User', 'is_active' => 0, 'date_expired' => null, 'mfa_level' => 1],
    ['jms_id' => 'U3', 'username' => 'carol', 'name' => 'Carol Example', 'email' => 'carol@example.org', 'system_role' => 'User', 'is_active' => 1, 'date_expired' => '2026-12-01 00:00:00', 'mfa_level' => -1],
    ['jms_id' => 'U4', 'username' => 'dave', 'name' => 'Dave Example', 'email' => '', 'system_role' => 'User', 'is_active' => 1, 'date_expired' => null, 'mfa_level' => 0],
];
$groups = ['alice' => ['Ops', 'DBA', 'Ops'], 'bob' => ['Ops']];
$m = $V::memberRows($users, $groups, ['systemadmin', 'system administrator'], $now);
check($m['without_email'] === 1 && count($m['rows']) === 3, 'a user without an email is counted, not sent');
check($m['rows'][0] === ['U1', 'alice@example.org', 'Alice Example', 'admin', 'active', 'DBA, Ops', 'false'],
      'admin by the review roles ("System Admin" = systemadmin), groups sorted and unique, MFA off');
check($m['rows'][1][4] === 'revoked' && $m['rows'][1][3] === 'user' && $m['rows'][1][6] === 'true', 'a disabled JumpServer user is revoked');
check($m['rows'][2][4] === 'revoked' && $m['rows'][2][6] === '', 'an expired JumpServer user is revoked; unknown MFA stays empty');

// --- holders and items -----------------------------------------------------------------------
$accounts = [
    ['jms_id' => 'A1', 'asset_jms_id' => 'H1', 'asset_name' => 'srv-app', 'address' => '192.0.2.10', 'name' => 'root', 'username' => 'root', 'privileged' => 1, 'is_active' => 1, 'date_change_secret' => '2026-06-01 00:00:00', 'date_account_created' => '2025-01-01 00:00:00'],
    ['jms_id' => 'A2', 'asset_jms_id' => 'H1', 'asset_name' => 'srv-app', 'address' => '192.0.2.10', 'name' => 'alice', 'username' => 'alice', 'privileged' => 0, 'is_active' => 1, 'date_change_secret' => null, 'date_account_created' => '2025-02-01 00:00:00'],
    ['jms_id' => 'A3', 'asset_jms_id' => 'H2', 'asset_name' => 'bmc-01', 'address' => '198.51.100.7', 'name' => 'Administrator', 'username' => 'Administrator', 'privileged' => 1, 'is_active' => 1, 'date_change_secret' => null, 'date_account_created' => null],
];
$detail = static fn (array $assets): string => (string) json_encode($assets);
$access = [
    ['user_jms_id' => 'U1', 'username' => 'alice', 'assets_detail' => $detail([
        ['id' => 'H1', 'rules' => [['state' => 'live', 'accounts' => '@USER']]],
        ['id' => 'H2', 'rules' => [['state' => 'expired', 'accounts' => '@ALL']]],
    ])],
    ['user_jms_id' => 'U2', 'username' => 'bob', 'assets_detail' => $detail([
        ['id' => 'H1', 'rules' => [['state' => 'live', 'accounts' => '@SPEC, root']]],
        ['id' => 'H2', 'rules' => [['state' => 'inactive', 'accounts' => '@ALL'], ['state' => 'live', 'accounts' => '@ALL']]],
    ])],
    ['user_jms_id' => 'U4', 'username' => 'dave', 'assets_detail' => $detail([
        ['id' => 'H1', 'rules' => [['state' => 'live', 'accounts' => '@ALL']]],
    ])],
    ['user_jms_id' => 'U9', 'username' => 'erin', 'assets_detail' => 'not json'],
];
$email_of = ['U1' => 'alice@example.org', 'U2' => 'bob@example.org', 'U4' => ''];
$h = $V::holders($accounts, $access, $email_of);
check(($h['A1'] ?? []) === ['bob@example.org', 'dave'], 'root on srv-app: bob (listed) and dave (@ALL, by login: no email)');
check(($h['A2'] ?? []) === ['alice@example.org', 'dave'], 'alice on srv-app: alice through @USER, dave through @ALL');
check(($h['A3'] ?? []) === ['bob@example.org'], 'bmc-01: only a live rule counts (alice expired, bob live)');

$items = $V::itemRows($accounts, $h, 'JumpServer Test', false);
check(count($items) === 2, 'privileged accounts only by default');
check($items[1] === ['A1', 'srv-app / root', 'JumpServer Test', 'root', '192.0.2.10', '2026-06-01T00:00:00Z', '2025-01-01T00:00:00Z', 'bob@example.org, dave'],
      'an item row: id, asset / account, collection, login, address, date changed, created, holders');
check($items[0][0] === 'A3' && $items[0][5] === '' && $items[0][6] === '', 'an account never changed and without a creation date has empty dates');
check(count($V::itemRows($accounts, $h, 'JumpServer Test', true)) === 3, 'all accounts when asked');

$b = $V::build(['users' => $users, 'groups' => $groups, 'accounts' => $accounts, 'access' => $access], ['systemadmin'], 'JumpServer Test', false, $now);
check(count($b['members']) === 3 && $b['without_email'] === 1 && count($b['items']) === 2 && $b['accounts_total'] === 3, 'build() puts both files together');

// --- pullAccounts: fixed field list, snapshot rule ------------------------------------------
function pull(array $pages, bool $fail = false): array
{
    global $E;
    $GLOBALS['API_PAGES'] = $pages;
    $GLOBALS['API_FAIL']  = $fail;
    $GLOBALS['API_ASKED'] = [];
    $db = new FakeDB(); $GLOBALS['DB'] = $db;
    $n = $E::pullAccounts(['https://x', 'k', 's', 'o'], new CronTask());
    $del = array_values(array_filter($db->seen, static fn($q) => isset($q['DELETE'])));
    $ins = array_values(array_filter($db->seen, static fn($q) => isset($q['INSERT'])));
    return [$n, $del, $ins];
}
[$n, $del, $ins] = pull([[
    ['id' => 'A1', 'name' => 'root', 'username' => 'root', 'privileged' => true, 'is_active' => true, 'secret' => 'S3cr3t-must-not-be-kept', 'secret_type' => 'password',
     'date_change_secret' => '2026-06-01T00:00:00Z', 'date_created' => '2025-01-01T00:00:00Z',
     'asset' => ['id' => 'H1', 'name' => 'srv-app', 'address' => '192.0.2.10', 'platform' => ['id' => 1]]],
], [
    ['id' => 'A2', 'name' => 'svc', 'username' => 'svc', 'privileged' => false, 'is_active' => false, 'asset' => ['id' => 'H2', 'name' => 'srv-db', 'address' => '192.0.2.11']],
]]);
check($n === 2 && count($del) === 1 && count($ins) === 2, 'two pages: one DELETE of the own rows, two INSERTs');
check(($GLOBALS['API_ASKED'][0] ?? null) === ['/api/v1/accounts/accounts/', $E::ACCOUNT_PAGE_SIZE], 'reads the accounts endpoint with the account page size');
check(($ins[0]['INSERT'] ?? '') === $E::ACCOUNTS_TABLE && $E::ACCOUNTS_TABLE === 'glpi_plugin_jumpserver_accounts', 'writes the accounts table');
$keys = array_keys($ins[0]['r']);
sort($keys);
check($keys === ['address', 'asset_jms_id', 'asset_name', 'date_account_created', 'date_change_secret', 'date_pulled', 'entities_id', 'is_active', 'jms_id', 'name', 'plugin_jumpserver_connections_id', 'privileged', 'username'],
      'only the listed metadata fields are stored (' . implode(', ', $keys) . ')');
check(!str_contains(json_encode($ins), 'S3cr3t'), 'the secret the API sent is nowhere in what is stored');
check($ins[0]['r']['privileged'] === 1 && $ins[1]['r']['privileged'] === 0 && $ins[1]['r']['is_active'] === 0, 'privileged and is_active as 0/1');
check($ins[0]['r']['date_change_secret'] === '2026-06-01 00:00:00' && $ins[1]['r']['date_change_secret'] === null, 'dates as SQL time, null when absent');
check((int) $ins[0]['r']['plugin_jumpserver_connections_id'] === 4 && (int) $ins[0]['r']['entities_id'] === 6, 'rows are stamped with the connection and its entity');
[$n, $del, $ins] = pull([], true);
check($n === -1 && $del === [] && $ins === [], 'a failed read keeps the previous snapshot');
[$n, $del, $ins] = pull([[['name' => 'no id']]]);
check($n === -1 && $del === [] && $ins === [], 'an account without id keeps the previous snapshot');

// --- wiring ----------------------------------------------------------------------------------
$hook = (string) file_get_contents(__DIR__ . '/../hook.php');
$ent  = (string) file_get_contents(__DIR__ . '/../inc/entitlement.class.php');
check(str_contains($hook, "\$accounts_table = 'glpi_plugin_jumpserver_accounts';"), 'install creates the accounts table');
check(!preg_match('/`(secret|password)[a-z_]*`\s+(VARCHAR|TEXT)/i', $hook), 'no secret or password text column in the schema');
check(str_contains($hook, "'email'     => \"VARCHAR(255)") && str_contains($hook, "'mfa_level' => \"TINYINT NOT NULL DEFAULT -1"), 'install adds email and mfa_level to jmsusers');
check(preg_match("/function plugin_integrasipaman_uninstall\(\): bool\s*\{.*'glpi_plugin_jumpserver_accounts',/s", $hook) === 1, 'uninstall drops the accounts table');
check(str_contains($ent, 'self::pullAccounts($credentials, $task);'), 'the entitlement run pulls the accounts');
check(file_exists(__DIR__ . '/../front/vaultexport.php'), 'the page exists');

echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
