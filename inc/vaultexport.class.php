<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * Vault export (4.18.0): JumpServer as the "Privileged access management
 * (PAM) solution" of grcmanager's Privileged accounts page.
 *
 * Two CSV files, with column names grcmanager's import recognises:
 *  - Vault members: the JumpServer users (email, name, role, status, user
 *    groups as collections, MFA);
 *  - Vault items: the accounts JumpServer keeps on its assets (asset and
 *    account name, login, asset address, when the secret was last changed,
 *    and who can use the account through a live permission rule).
 *
 * Metadata only. The account pull keeps a fixed list of fields and never
 * the secret; no header here contains a word grcmanager refuses as a secret
 * column. Nothing is written to grcmanager: the person downloads the files
 * and imports them there (source "PAM"). Writes to grcmanager go through
 * grcbridge only (suite hub rule A).
 *
 * The build functions are pure (no database, no session, no clock) and are
 * tested on invented data in tests/vaultexport_test.php; load() is the only
 * part that reads the database.
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die('Sorry. You can not access this file directly');
}

require_once __DIR__ . '/connection.class.php';
require_once __DIR__ . '/entitlement.class.php';
require_once __DIR__ . '/accessindex.class.php';
require_once __DIR__ . '/adminreview.class.php';

class PluginIntegrasipamanVaultExport
{
    public const KIND_MEMBERS = 'members';
    public const KIND_ITEMS   = 'items';

    /** grcmanager MEMBER_FIELDS aliases: id, email, name, role, status, collections, mfa. */
    public const MEMBER_COLUMNS = ['ID', 'Email', 'Name', 'Role', 'Status', 'Collections', 'MFA'];

    /**
     * grcmanager ENTRY_FIELDS aliases: id, name, collection, username, address,
     * datechanged (first choice), created (last resort, as for a Bitwarden item
     * whose password was never changed), holders.
     */
    public const ITEM_COLUMNS = ['ID', 'Name', 'Collection', 'Username', 'Address', 'Date changed', 'Created', 'Holders'];

    /** Rule account specifiers that name no stored account (JumpServer). */
    private const NO_ACCOUNT = ['@input', '@anon', '@spec'];

    // --- pure ------------------------------------------------------------------

    /**
     * Whether a rule's account list ("@ALL, root, ...") lets $login use the
     * account $name / $username. @ALL: every account; @USER: the account
     * whose username is the person's own login; otherwise a listed name or
     * username (JumpServer matches either).
     */
    public static function ruleAllows(string $rule_accounts, string $name, string $username, string $login): bool
    {
        $name     = strtolower(trim($name));
        $username = strtolower(trim($username));
        $login    = strtolower(trim($login));
        foreach (explode(',', $rule_accounts) as $spec) {
            $spec = strtolower(trim($spec));
            if ($spec === '' || in_array($spec, self::NO_ACCOUNT, true)) {
                continue;
            }
            if ($spec === '@all') {
                return true;
            }
            if ($spec === '@user') {
                if ($login !== '' && $login === $username) {
                    return true;
                }
                continue;
            }
            if ($spec === $name || $spec === $username) {
                return true;
            }
        }

        return false;
    }

    /**
     * MFA from the stored level: -1 unknown -> '', 0 -> 'false', 1 or 2 -> 'true'.
     */
    public static function mfaCell(int $level): string
    {
        if ($level < 0) {
            return '';
        }

        return $level > 0 ? 'true' : 'false';
    }

    /** A stored SQL time as UTC ISO 8601, '' when empty or unreadable. */
    public static function utc(?string $sql_time): string
    {
        $sql_time = trim((string) $sql_time);
        if ($sql_time === '') {
            return '';
        }
        $ts = strtotime($sql_time);

        return $ts === false ? '' : gmdate('Y-m-d\TH:i:s\Z', $ts);
    }

    /**
     * One CSV row per JumpServer user that has an email address. grcmanager
     * keys members by email and drops a row without one, so such users are
     * counted, not sent.
     *
     * @param list<array<string,mixed>>  $users  jmsusers rows: jms_id, username, name, email, system_role, is_active, date_expired, mfa_level
     * @param array<string,list<string>> $groups lower-case login => user group names
     * @param list<string>               $admin_roles lower-cased role names counted as admin (Admin users review setting)
     * @return array{rows: list<list<string>>, without_email: int}
     */
    public static function memberRows(array $users, array $groups, array $admin_roles, string $now): array
    {
        $admin_keys = [];
        foreach ($admin_roles as $role) {
            $admin_keys[PluginIntegrasipamanAdminReview::roleKey($role)] = true;
        }

        $rows    = [];
        $without = 0;
        foreach ($users as $u) {
            $email = trim((string) ($u['email'] ?? ''));
            if ($email === '') {
                $without++;
                continue;
            }
            $is_admin = false;
            foreach (explode(',', (string) ($u['system_role'] ?? '')) as $role) {
                if (isset($admin_keys[PluginIntegrasipamanAdminReview::roleKey($role)])) {
                    $is_admin = true;
                    break;
                }
            }
            $expired = (string) ($u['date_expired'] ?? '');
            $revoked = (int) ($u['is_active'] ?? 1) === 0 || ($expired !== '' && $expired <= $now);
            $login   = strtolower((string) ($u['username'] ?? ''));
            $names   = array_values(array_unique($groups[$login] ?? []));
            sort($names, SORT_STRING | SORT_FLAG_CASE);

            $rows[] = [
                (string) ($u['jms_id'] ?? ''),
                $email,
                (string) ($u['name'] ?? ''),
                $is_admin ? 'admin' : 'user',
                $revoked ? 'revoked' : 'active',
                implode(', ', $names),
                self::mfaCell((int) ($u['mfa_level'] ?? -1)),
            ];
        }
        usort($rows, static fn(array $a, array $b): int => strcasecmp($a[1], $b[1]));

        return ['rows' => $rows, 'without_email' => $without];
    }

    /**
     * Who can use each account: people whose access report row (accessusers)
     * reaches the account's asset through a LIVE rule that allows the
     * account. Expired or inactive rules do not count: the vault page asks
     * who can reach the account now.
     *
     * @param list<array<string,mixed>> $access accessusers rows: user_jms_id, username, assets_detail (JSON)
     * @param array<string,string>      $email_of user_jms_id => email
     * @return array<string,list<string>> account jms_id => holders (email, else login), sorted
     */
    public static function holders(array $accounts, array $access, array $email_of): array
    {
        $by_asset = [];
        foreach ($accounts as $a) {
            $by_asset[(string) ($a['asset_jms_id'] ?? '')][] = $a;
        }

        $out = [];
        foreach ($access as $person) {
            $uid    = (string) ($person['user_jms_id'] ?? '');
            $login  = (string) ($person['username'] ?? '');
            $who    = trim((string) ($email_of[$uid] ?? ''));
            $who    = $who !== '' ? $who : $login;
            $detail = json_decode((string) ($person['assets_detail'] ?? ''), true);
            if ($who === '' || !is_array($detail)) {
                continue;
            }
            foreach ($detail as $asset) {
                $asset_id = is_array($asset) ? (string) ($asset['id'] ?? '') : '';
                if ($asset_id === '' || !isset($by_asset[$asset_id])) {
                    continue;
                }
                foreach ((array) ($asset['rules'] ?? []) as $rule) {
                    if (!is_array($rule) || ($rule['state'] ?? '') !== 'live') {
                        continue;
                    }
                    foreach ($by_asset[$asset_id] as $account) {
                        if (self::ruleAllows(
                            (string) ($rule['accounts'] ?? ''),
                            (string) ($account['name'] ?? ''),
                            (string) ($account['username'] ?? ''),
                            $login
                        )) {
                            $out[(string) $account['jms_id']][strtolower($who)] = $who;
                        }
                    }
                }
            }
        }

        $sorted = [];
        foreach ($out as $id => $set) {
            $list = array_values($set);
            sort($list, SORT_STRING | SORT_FLAG_CASE);
            $sorted[$id] = $list;
        }

        return $sorted;
    }

    /**
     * One CSV row per JumpServer account (privileged ones only unless $all).
     *
     * @param list<array<string,mixed>>   $accounts accounts rows
     * @param array<string,list<string>>  $holders  from holders()
     * @return list<list<string>>
     */
    public static function itemRows(array $accounts, array $holders, string $collection, bool $all): array
    {
        $rows = [];
        foreach ($accounts as $a) {
            if (!$all && (int) ($a['privileged'] ?? 0) !== 1) {
                continue;
            }
            $asset   = trim((string) ($a['asset_name'] ?? ''));
            $account = trim((string) ($a['name'] ?? ''));
            if ($account === '') {
                $account = trim((string) ($a['username'] ?? ''));
            }
            $id = (string) ($a['jms_id'] ?? '');
            $rows[] = [
                $id,
                $asset !== '' ? $asset . ' / ' . $account : $account,
                $collection,
                (string) ($a['username'] ?? ''),
                (string) ($a['address'] ?? ''),
                self::utc($a['date_change_secret'] ?? null),
                self::utc($a['date_account_created'] ?? null),
                implode(', ', $holders[$id] ?? []),
            ];
        }
        usort($rows, static fn(array $a, array $b): int => strcasecmp($a[1], $b[1]) ?: strcmp($a[0], $b[0]));

        return $rows;
    }

    // --- database --------------------------------------------------------------

    /**
     * The tables both files are built from, for one connection, kept to the
     * viewer's entities.
     *
     * @return array{users: list<array<string,mixed>>, groups: array<string,list<string>>, accounts: list<array<string,mixed>>, access: list<array<string,mixed>>, users_pulled: string, accounts_pulled: string}
     */
    public static function load(PluginIntegrasipamanConnection $connection): array
    {
        global $DB;

        $fk  = PluginIntegrasipamanConnection::FK;
        $cid = $connection->id();
        $out = ['users' => [], 'groups' => [], 'accounts' => [], 'access' => [], 'users_pulled' => '', 'accounts_pulled' => ''];

        $cols = ['jms_id', 'username', 'name', 'system_role', 'date_pulled'];
        foreach (['is_active', 'date_expired', 'email', 'mfa_level'] as $col) {
            if ($DB->fieldExists(PluginIntegrasipamanEntitlement::JMSUSERS_TABLE, $col)) {
                $cols[] = $col;
            }
        }
        foreach ($DB->request([
            'SELECT' => $cols,
            'FROM'   => PluginIntegrasipamanEntitlement::JMSUSERS_TABLE,
            'WHERE'  => [$fk => $cid] + PluginIntegrasipamanConnection::viewer(),
        ]) as $row) {
            $out['users'][] = $row;
            $out['users_pulled'] = max($out['users_pulled'], (string) ($row['date_pulled'] ?? ''));
        }

        if ($DB->tableExists(PluginIntegrasipamanEntitlement::MEMBERS_TABLE) && $DB->tableExists(PluginIntegrasipamanEntitlement::GROUPS_TABLE)) {
            foreach ($DB->request([
                'SELECT'     => ['m.user_login', 'g.name'],
                'FROM'       => PluginIntegrasipamanEntitlement::MEMBERS_TABLE . ' AS m',
                'INNER JOIN' => [PluginIntegrasipamanEntitlement::GROUPS_TABLE . ' AS g' => ['ON' => ['m' => 'user_groups_jms_id', 'g' => 'jms_id']]],
                'WHERE'      => ['m.' . $fk => $cid, 'g.' . $fk => $cid, ['NOT' => ['m.user_login' => '']]] + PluginIntegrasipamanConnection::viewer('m'),
            ]) as $g) {
                $out['groups'][strtolower((string) $g['user_login'])][] = (string) $g['name'];
            }
        }

        if ($DB->tableExists(PluginIntegrasipamanEntitlement::ACCOUNTS_TABLE)) {
            foreach ($DB->request([
                'SELECT' => ['jms_id', 'asset_jms_id', 'asset_name', 'address', 'name', 'username', 'privileged',
                    'is_active', 'date_change_secret', 'date_account_created', 'date_pulled'],
                'FROM'   => PluginIntegrasipamanEntitlement::ACCOUNTS_TABLE,
                'WHERE'  => [$fk => $cid] + PluginIntegrasipamanConnection::viewer(),
            ]) as $row) {
                $out['accounts'][] = $row;
                $out['accounts_pulled'] = max($out['accounts_pulled'], (string) ($row['date_pulled'] ?? ''));
            }
        }

        foreach ($DB->request([
            'SELECT' => ['user_jms_id', 'username', 'assets_detail'],
            'FROM'   => PluginIntegrasipamanAccessIndex::USERS_TABLE,
            'WHERE'  => [$fk => $cid] + PluginIntegrasipamanConnection::viewer(),
        ]) as $row) {
            $out['access'][] = $row;
        }

        return $out;
    }

    /**
     * Both files' rows from load()'s data.
     *
     * @param array<string,mixed> $data
     * @return array{members: list<list<string>>, without_email: int, items: list<list<string>>, accounts_total: int}
     */
    public static function build(array $data, array $admin_roles, string $collection, bool $all, string $now): array
    {
        $members  = self::memberRows($data['users'], $data['groups'], $admin_roles, $now);
        $email_of = [];
        foreach ($data['users'] as $u) {
            $email_of[(string) ($u['jms_id'] ?? '')] = (string) ($u['email'] ?? '');
        }
        $holders = self::holders($data['accounts'], $data['access'], $email_of);

        return [
            'members'        => $members['rows'],
            'without_email'  => $members['without_email'],
            'items'          => self::itemRows($data['accounts'], $holders, $collection, $all),
            'accounts_total' => count($data['accounts']),
        ];
    }
}
