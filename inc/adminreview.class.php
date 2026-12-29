<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * 4.17.0: Admin users review. Who integrasipaman treats as a JumpServer
 * admin, why, and whether that still holds - the content of the periodic
 * privileged-access review (ISO 27001 A.5.18 / A.8.2) that grcmanager's
 * Periodic review ticket asks for.
 *
 * Being an admin here matters: a high-risk command an admin runs on a
 * production asset is rated MEDIUM instead of HIGH (RiskEval::priorityNote()).
 *
 * An account is an admin in three ways (Correlation::resolveUserRow()):
 *   group    - its GLPI user is in a group of correlation_admin_groups;
 *   fallback - its JumpServer user string is a line of jumpserver_admin_users;
 *   manual   - someone set the user map row by hand (is_manual = 1).
 * Plus fallback lines no user map row carries yet: RiskEval would still
 * treat that user as an admin the day it shows up.
 *
 * Per row the reviewer records a decision (approved / to change / to
 * remove, a comment required for the last two), kept append-only in
 * glpi_plugin_jumpserver_adminreviews so every earlier decision stays as
 * evidence. A decision older than the review period makes the row due again.
 *
 * build() is pure (tested offline); load() reads the tables the existing
 * cron jobs fill. Nothing here calls JumpServer.
 * Spec: docs/superpowers/specs/2026-12-29-admin-users-review-design.md
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die('Sorry. You can not access this file directly');
}

class PluginIntegrasipamanAdminReview
{
    public const TABLE = 'glpi_plugin_jumpserver_adminreviews';

    public const DECISION_APPROVED = 'approved';
    public const DECISION_CHANGE   = 'change';
    public const DECISION_REMOVE   = 'remove';
    public const DECISIONS         = [self::DECISION_APPROVED, self::DECISION_CHANGE, self::DECISION_REMOVE];

    public const COMMENT_MAX = 1000;

    /** A user pull older than this is not trusted to say an account is gone. */
    public const STALE_PULL_DAYS = 2;

    /** Window of the "high-risk commands lowered" count. */
    public const LOWERED_DAYS = 90;

    // Instance-wide settings (glpi_configs, plugin context), edited on the page.
    public const KEY_IDLE_DAYS   = 'adminreview_idle_days';
    public const KEY_PERIOD_DAYS = 'adminreview_period_days';
    public const KEY_ROLES       = 'adminreview_admin_roles';

    public const SETTING_DEFAULTS = [
        self::KEY_IDLE_DAYS   => '90',
        self::KEY_PERIOD_DAYS => '90',
        // JumpServer's built-in system admin role: its name, and its display name.
        self::KEY_ROLES       => 'SystemAdmin, System administrator',
    ];

    // Flags: what the reviewer must look at. Order = display order.
    public const FLAG_NOT_IN_JMS      = 'not_in_jumpserver';
    public const FLAG_JMS_DISABLED    = 'jumpserver_disabled';
    public const FLAG_JMS_EXPIRED     = 'jumpserver_expired';
    public const FLAG_GLPI_INACTIVE   = 'glpi_inactive';
    public const FLAG_GLPI_DELETED    = 'glpi_deleted';
    public const FLAG_IDLE            = 'idle';
    public const FLAG_NOT_JMS_ADMIN   = 'not_jumpserver_admin';
    public const FLAG_NEVER_SEEN      = 'fallback_never_seen';
    public const FLAG_DUPLICATE       = 'fallback_duplicate';
    public const FLAG_MANUAL          = 'manual';

    public const SOURCE_GROUP    = 'group';
    public const SOURCE_FALLBACK = 'fallback';
    public const SOURCE_MANUAL   = 'manual';
    public const SOURCE_OTHER    = 'other';

    // --- settings ------------------------------------------------------------

    /**
     * The three settings, validated: days 1..3650, roles a lower-cased list.
     *
     * @param array<string,mixed> $stored glpi_configs values of the plugin context
     * @return array{idle_days:int, period_days:int, roles:list<string>, roles_text:string}
     */
    public static function settings(array $stored): array
    {
        $days = static function ($value, int $default): int {
            $value = trim((string) $value);
            if ($value === '' || !ctype_digit($value)) {
                return $default;
            }
            return max(1, min(3650, (int) $value));
        };

        $roles_text = trim((string) ($stored[self::KEY_ROLES] ?? self::SETTING_DEFAULTS[self::KEY_ROLES]));

        return [
            'idle_days'   => $days($stored[self::KEY_IDLE_DAYS] ?? '', (int) self::SETTING_DEFAULTS[self::KEY_IDLE_DAYS]),
            'period_days' => $days($stored[self::KEY_PERIOD_DAYS] ?? '', (int) self::SETTING_DEFAULTS[self::KEY_PERIOD_DAYS]),
            'roles'       => self::splitRoles($roles_text),
            'roles_text'  => $roles_text,
        ];
    }

    /**
     * The role list as typed, tidied for storage: trimmed, one ", " between
     * names, duplicates (case-insensitive) dropped, the first spelling kept.
     */
    public static function tidyRoles(string $text): string
    {
        $out = [];
        foreach (preg_split('/[,\r\n]+/', $text) as $part) {
            $part = trim($part);
            if ($part !== '' && !isset($out[strtolower($part)])) {
                $out[strtolower($part)] = $part;
            }
        }

        return implode(', ', $out);
    }

    /** @return list<string> lower-cased, trimmed, unique; commas or new lines separate */
    public static function splitRoles(string $text): array
    {
        $out = [];
        foreach (preg_split('/[,\r\n]+/', $text) as $part) {
            $part = strtolower(trim($part));
            if ($part !== '') {
                $out[$part] = true;
            }
        }

        return array_keys($out);
    }

    // --- pure helpers ----------------------------------------------------------

    /**
     * The login in the brackets at the end of "Full Name(login)", trimmed.
     * Same rule as PluginIntegrasipamanCorrelation::parseLogin().
     */
    public static function loginOf(string $jms_user): string
    {
        return preg_match('/\(([^()]*)\)\s*$/', $jms_user, $m) ? trim($m[1]) : '';
    }

    /**
     * The fallback list as RiskEval reads it: one entry per line, trimmed,
     * blank lines and "#" comments skipped, compared to the JumpServer user
     * string exactly. Duplicate lines collapse to one.
     *
     * @return list<string>
     */
    public static function fallbackLines(string $raw): array
    {
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', $raw) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#') {
                continue;
            }
            $out[$line] = true;
        }

        return array_keys($out);
    }

    /**
     * Logins (lower case) that appear on more than one fallback line, e.g.
     * two spellings of one person's name.
     *
     * @param list<string> $lines
     * @return array<string,true>
     */
    public static function duplicateLogins(array $lines): array
    {
        $count = [];
        foreach ($lines as $line) {
            $login = strtolower(self::loginOf($line));
            if ($login !== '') {
                $count[$login] = ($count[$login] ?? 0) + 1;
            }
        }

        return array_fill_keys(array_keys(array_filter($count, static fn (int $n): bool => $n > 1)), true);
    }

    /** Whole days from $then to $now; null when $then is empty or unreadable. */
    public static function daysSince(string $then, string $now): ?int
    {
        $a = $then === '' ? false : strtotime($then);
        $b = strtotime($now);
        if ($a === false || $b === false) {
            return null;
        }

        return (int) floor(($b - $a) / 86400);
    }

    /** '' when the decision may be stored, else why not. */
    public static function validateDecision(string $decision, string $comment): string
    {
        if (!in_array($decision, self::DECISIONS, true)) {
            return __('Unknown decision.', 'integrasipaman');
        }
        if ($decision !== self::DECISION_APPROVED && trim($comment) === '') {
            return __('A comment is required to change or remove an access.', 'integrasipaman');
        }
        if (mb_strlen($comment) > self::COMMENT_MAX) {
            return sprintf(__('The comment is longer than %d characters.', 'integrasipaman'), self::COMMENT_MAX);
        }

        return '';
    }

    /**
     * Decode a value the page posted hex-encoded (the WAF never sees the
     * JumpServer user string or the comment). Null when not valid hex of
     * UTF-8 text.
     */
    public static function fromHex($value): ?string
    {
        if (!is_string($value)) {
            return null;
        }
        $hex = strtolower($value);
        if ((strlen($hex) % 2) !== 0 || ($hex !== '' && !ctype_xdigit($hex))) {
            return null;
        }
        $text = $hex === '' ? '' : hex2bin($hex);
        if ($text === false || preg_match('//u', $text) !== 1) {
            return null;
        }

        return $text;
    }

    // --- the rows ----------------------------------------------------------------

    /**
     * One row per admin of one connection.
     *
     * @param array{
     *   map: list<array<string,mixed>>,
     *   fallback: string,
     *   groups: array<int,list<string>>,
     *   glpi_users: array<int,array{name:string,is_active:int,is_deleted:int}>,
     *   jms: array<string,array<string,mixed>>,
     *   pull_date: string,
     *   last_session: array<string,string>,
     *   last_command: array<string,string>,
     *   lowered: array<string,int>,
     *   decisions: array<string,array<string,mixed>>
     * } $data jms keyed by lower-case username; the last four keyed by JumpServer user string
     * @param array{idle_days:int, period_days:int, roles:list<string>} $settings
     * @return array{rows: list<array<string,mixed>>, pull_fresh: bool, reviewed: int, total: int}
     */
    public static function build(array $data, array $settings, string $now): array
    {
        $pull_age   = self::daysSince((string) ($data['pull_date'] ?? ''), $now);
        $pull_fresh = $pull_age !== null && $pull_age <= self::STALE_PULL_DAYS && ($data['jms'] ?? []) !== [];

        $lines      = self::fallbackLines((string) ($data['fallback'] ?? ''));
        $line_set   = array_fill_keys($lines, true);
        $duplicates = self::duplicateLogins($lines);

        $mapped = [];
        $candidates = [];
        foreach ($data['map'] ?? [] as $m) {
            $jms_user = (string) ($m['jms_user'] ?? '');
            if ($jms_user === '') {
                continue;
            }
            $mapped[$jms_user] = true;
            if ((int) ($m['is_admin'] ?? 0) !== 1) {
                continue;
            }
            if ((int) ($m['is_manual'] ?? 0) === 1) {
                $source = self::SOURCE_MANUAL;
            } elseif (($m['resolve_method'] ?? '') === 'group') {
                $source = self::SOURCE_GROUP;
            } elseif (($m['resolve_method'] ?? '') === 'name_fallback') {
                $source = self::SOURCE_FALLBACK;
            } else {
                $source = self::SOURCE_OTHER;
            }
            $candidates[] = [
                'jms_user'  => $jms_user,
                'login'     => trim((string) ($m['parsed_login'] ?? '')) ?: self::loginOf($jms_user),
                'source'    => $source,
                'users_id'  => (int) ($m['users_id'] ?? 0),
                'note'      => (string) ($m['note'] ?? ''),
                'map_id'    => (int) ($m['id'] ?? 0),
                'in_map'    => true,
            ];
        }
        // A fallback line no map row carries: RiskEval reads the list for it.
        foreach ($lines as $line) {
            if (!isset($mapped[$line])) {
                $candidates[] = [
                    'jms_user' => $line,
                    'login'    => self::loginOf($line),
                    'source'   => self::SOURCE_FALLBACK,
                    'users_id' => 0,
                    'note'     => '',
                    'map_id'   => 0,
                    'in_map'   => false,
                ];
            }
        }

        $rows     = [];
        $reviewed = 0;
        foreach ($candidates as $c) {
            $jms_user = $c['jms_user'];
            $flags    = [];

            // JumpServer account, by the login in brackets, case-insensitive.
            $account = $c['login'] === '' ? null : ($data['jms'][strtolower($c['login'])] ?? null);
            if ($pull_fresh) {
                if ($account === null) {
                    $flags[] = self::FLAG_NOT_IN_JMS;
                } else {
                    if (array_key_exists('is_active', $account) && (int) $account['is_active'] === 0) {
                        $flags[] = self::FLAG_JMS_DISABLED;
                    }
                    $expires = (string) ($account['date_expired'] ?? '');
                    if ($expires !== '' && strtotime($expires) !== false && strtotime($expires) <= strtotime($now)) {
                        $flags[] = self::FLAG_JMS_EXPIRED;
                    }
                }
            }

            // GLPI user: matched (group / manual / login) - active, inactive, gone.
            $glpi_status = 'none';
            $glpi_name   = '';
            if ($c['users_id'] > 0) {
                $u = $data['glpi_users'][$c['users_id']] ?? null;
                if ($u === null || (int) ($u['is_deleted'] ?? 0) === 1) {
                    $glpi_status = 'deleted';
                    $flags[]     = self::FLAG_GLPI_DELETED;
                } elseif ((int) ($u['is_active'] ?? 1) === 0) {
                    $glpi_status = 'inactive';
                    $flags[]     = self::FLAG_GLPI_INACTIVE;
                } else {
                    $glpi_status = 'active';
                }
                $glpi_name = (string) ($u['name'] ?? '');
            }

            $last_session = (string) ($data['last_session'][$jms_user] ?? '');
            $last_command = (string) ($data['last_command'][$jms_user] ?? '');
            $last_activity = max($last_session, $last_command);
            $never_seen    = $last_activity === '' && !$c['in_map'];

            if ($never_seen) {
                $flags[] = self::FLAG_NEVER_SEEN;
            } else {
                $idle = self::daysSince($last_activity, $now);
                if ($idle === null || $idle >= $settings['idle_days']) {
                    $flags[] = self::FLAG_IDLE;
                }
            }

            $role = $account === null ? '' : (string) ($account['system_role'] ?? '');
            if ($pull_fresh && $account !== null && $settings['roles'] !== []) {
                $has = false;
                foreach (self::splitRoles($role) as $r) {
                    if (in_array($r, $settings['roles'], true)) {
                        $has = true;
                        break;
                    }
                }
                if (!$has) {
                    $flags[] = self::FLAG_NOT_JMS_ADMIN;
                }
            }

            if (isset($line_set[$jms_user]) && $c['login'] !== '' && isset($duplicates[strtolower($c['login'])])) {
                $flags[] = self::FLAG_DUPLICATE;
            }
            if ($c['source'] === self::SOURCE_MANUAL) {
                $flags[] = self::FLAG_MANUAL;
            }

            $decision = $data['decisions'][$jms_user] ?? null;
            $age      = $decision === null ? null : self::daysSince((string) ($decision['date_creation'] ?? ''), $now);
            $due      = $decision === null || $age === null || $age >= $settings['period_days'];
            if (!$due) {
                $reviewed++;
            }

            $rows[] = $c + [
                'groups'        => $c['source'] === self::SOURCE_GROUP ? ($data['groups'][$c['users_id']] ?? []) : [],
                'glpi_status'   => $glpi_status,
                'glpi_name'     => $glpi_name,
                'jms_present'   => $pull_fresh ? $account !== null : null,
                'jms_account'   => $account,
                'jms_role'      => $role,
                'last_session'  => $last_session,
                'last_command'  => $last_command,
                'last_activity' => $last_activity,
                'lowered'       => (int) ($data['lowered'][$jms_user] ?? 0),
                'flags'         => $flags,
                'decision'      => $decision,
                'due'           => $due,
            ];
        }

        // Flagged first, then due, then by JumpServer user.
        usort($rows, static function (array $a, array $b): int {
            return [($a['flags'] === []), !$a['due'], strtolower($a['jms_user'])]
                <=> [($b['flags'] === []), !$b['due'], strtolower($b['jms_user'])];
        });

        return ['rows' => $rows, 'pull_fresh' => $pull_fresh, 'reviewed' => $reviewed, 'total' => count($rows)];
    }

    /** @return array<string,string> flag => label */
    public static function flagLabels(int $idle_days): array
    {
        return [
            self::FLAG_NOT_IN_JMS    => __('Not in JumpServer', 'integrasipaman'),
            self::FLAG_JMS_DISABLED  => __('Disabled in JumpServer', 'integrasipaman'),
            self::FLAG_JMS_EXPIRED   => __('Expired in JumpServer', 'integrasipaman'),
            self::FLAG_GLPI_INACTIVE => __('GLPI user inactive', 'integrasipaman'),
            self::FLAG_GLPI_DELETED  => __('GLPI user deleted', 'integrasipaman'),
            self::FLAG_IDLE          => sprintf(__('No activity for %d days', 'integrasipaman'), $idle_days),
            self::FLAG_NOT_JMS_ADMIN => __('Not an admin role in JumpServer', 'integrasipaman'),
            self::FLAG_NEVER_SEEN    => __('Fallback line never seen', 'integrasipaman'),
            self::FLAG_DUPLICATE     => __('Fallback duplicate', 'integrasipaman'),
            self::FLAG_MANUAL        => __('Manual override', 'integrasipaman'),
        ];
    }

    /** @return array<string,string> */
    public static function sourceLabels(): array
    {
        return [
            self::SOURCE_GROUP    => __('GLPI group', 'integrasipaman'),
            self::SOURCE_FALLBACK => __('Fallback list', 'integrasipaman'),
            self::SOURCE_MANUAL   => __('Manual', 'integrasipaman'),
            self::SOURCE_OTHER    => __('Other', 'integrasipaman'),
        ];
    }

    /** @return array<string,string> */
    public static function decisionLabels(): array
    {
        return [
            self::DECISION_APPROVED => __('Access approved', 'integrasipaman'),
            self::DECISION_CHANGE   => __('To change', 'integrasipaman'),
            self::DECISION_REMOVE   => __('To remove', 'integrasipaman'),
        ];
    }

    // --- reading -----------------------------------------------------------------

    /**
     * The connections the signed-in user may review: active ones whose entity
     * is one of the user's active entities.
     *
     * @return array<int,PluginIntegrasipamanConnection>
     */
    public static function visibleConnections(): array
    {
        $out = [];
        foreach (PluginIntegrasipamanConnection::all() as $id => $connection) {
            if (PluginIntegrasipamanConnection::canSee($connection->entity())) {
                $out[$id] = $connection;
            }
        }

        return $out;
    }

    /**
     * Everything build() needs for one connection, read from the tables the
     * cron jobs fill. Every row of a stamped table is kept to the connection
     * and to the viewer's entities.
     *
     * @return array<string,mixed>
     */
    public static function load(PluginIntegrasipamanConnection $connection, string $now): array
    {
        global $DB;

        $fk    = PluginIntegrasipamanConnection::FK;
        $cid   = $connection->id();
        $rules = PluginIntegrasipamanRuleSettings::forConnection($connection);

        $data = [
            'map' => [], 'fallback' => (string) ($rules['jumpserver_admin_users'] ?? ''), 'groups' => [],
            'glpi_users' => [], 'jms' => [], 'pull_date' => '', 'last_session' => [], 'last_command' => [],
            'lowered' => [], 'decisions' => [],
        ];

        foreach ($DB->request([
            'SELECT' => ['id', 'jms_user', 'parsed_login', 'users_id', 'is_admin', 'resolve_method', 'is_manual', 'note'],
            'FROM'   => 'glpi_plugin_jumpserver_usermap',
            'WHERE'  => [$fk => $cid] + PluginIntegrasipamanConnection::viewer(),
        ]) as $row) {
            $data['map'][] = $row;
        }

        $admin_jms = [];
        $user_ids  = [];
        foreach ($data['map'] as $row) {
            if ((int) $row['is_admin'] === 1) {
                $admin_jms[(string) $row['jms_user']] = true;
                if ((int) $row['users_id'] > 0) {
                    $user_ids[(int) $row['users_id']] = true;
                }
            }
        }
        foreach (self::fallbackLines($data['fallback']) as $line) {
            $admin_jms[$line] = true;
        }
        $admin_jms = array_keys($admin_jms);
        $user_ids  = array_keys($user_ids);

        if ($user_ids !== []) {
            foreach ($DB->request([
                'SELECT' => ['id', 'name', 'is_active', 'is_deleted'],
                'FROM'   => 'glpi_users',
                'WHERE'  => ['id' => $user_ids],
            ]) as $u) {
                $data['glpi_users'][(int) $u['id']] = $u;
            }

            $group_ids = array_values(array_filter(array_map('intval', explode(',', (string) ($rules['correlation_admin_groups'] ?? '')))));
            if ($group_ids !== []) {
                foreach ($DB->request([
                    'SELECT'     => ['gu.users_id', 'g.completename'],
                    'FROM'       => 'glpi_groups_users AS gu',
                    'INNER JOIN' => ['glpi_groups AS g' => ['ON' => ['gu' => 'groups_id', 'g' => 'id']]],
                    'WHERE'      => ['gu.users_id' => $user_ids, 'gu.groups_id' => $group_ids],
                ]) as $g) {
                    $data['groups'][(int) $g['users_id']][] = (string) $g['completename'];
                }
            }
        }

        $jms_cols = ['username', 'name', 'system_role', 'date_pulled'];
        foreach (['is_active', 'last_login', 'date_expired'] as $col) {
            if ($DB->fieldExists('glpi_plugin_jumpserver_jmsusers', $col)) {
                $jms_cols[] = $col;
            }
        }
        foreach ($DB->request([
            'SELECT' => $jms_cols,
            'FROM'   => 'glpi_plugin_jumpserver_jmsusers',
            'WHERE'  => [$fk => $cid] + PluginIntegrasipamanConnection::viewer(),
        ]) as $j) {
            $data['jms'][strtolower((string) $j['username'])] = $j;
            $data['pull_date'] = max($data['pull_date'], (string) ($j['date_pulled'] ?? ''));
        }

        if ($admin_jms !== []) {
            foreach ([
                ['glpi_plugin_jumpserver_sessions', 'date_start', 'last_session'],
                ['glpi_plugin_jumpserver_commands', 'executed_at', 'last_command'],
            ] as [$table, $col, $key]) {
                foreach ($DB->request([
                    'SELECT'  => ['jms_user', new QueryExpression('MAX(' . $DB->quoteName($col) . ') AS ' . $DB->quoteName('last'))],
                    'FROM'    => $table,
                    'WHERE'   => [$fk => $cid, 'jms_user' => $admin_jms] + PluginIntegrasipamanConnection::viewer(),
                    'GROUPBY' => 'jms_user',
                ]) as $r) {
                    $data[$key][(string) $r['jms_user']] = (string) ($r['last'] ?? '');
                }
            }

            $since = date('Y-m-d H:i:s', strtotime($now) - self::LOWERED_DAYS * 86400);
            foreach ($DB->request([
                'SELECT'     => ['c.jms_user', new QueryExpression('COUNT(*) AS ' . $DB->quoteName('n'))],
                'FROM'       => 'glpi_plugin_jumpserver_commands AS c',
                'INNER JOIN' => ['glpi_plugin_jumpserver_command_eval AS e' => ['ON' => ['e' => 'commands_id', 'c' => 'id']]],
                'WHERE'      => [
                    'c.' . $fk          => $cid,
                    'c.jms_user'        => $admin_jms,
                    'e.is_high_risk'    => 1,
                    'e.asset_class'     => 'production',
                    'e.user_is_admin'   => 1,
                    ['c.executed_at'    => ['>=', $since]],
                ] + PluginIntegrasipamanConnection::viewer('c'),
                'GROUPBY'    => 'c.jms_user',
            ]) as $r) {
                $data['lowered'][(string) $r['jms_user']] = (int) $r['n'];
            }
        }

        $data['decisions'] = self::latestDecisions($cid);

        return $data;
    }

    /**
     * The latest decision per JumpServer user of a connection, with the
     * reviewer's name.
     *
     * @return array<string,array<string,mixed>>
     */
    public static function latestDecisions(int $connection_id): array
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return [];
        }

        $out = [];
        foreach ($DB->request([
            'SELECT'    => ['r.jms_user', 'r.decision', 'r.comment', 'r.users_id', 'r.date_creation', 'u.name AS reviewer'],
            'FROM'      => self::TABLE . ' AS r',
            'LEFT JOIN' => ['glpi_users AS u' => ['ON' => ['r' => 'users_id', 'u' => 'id']]],
            'WHERE'     => ['r.' . PluginIntegrasipamanConnection::FK => $connection_id] + PluginIntegrasipamanConnection::viewer('r'),
            'ORDER'     => ['r.id DESC'],
        ]) as $r) {
            $key = (string) $r['jms_user'];
            if (!isset($out[$key])) {
                $out[$key] = $r;
            }
        }

        return $out;
    }

    // --- writing -----------------------------------------------------------------

    /**
     * Store one decision (append-only). The caller has checked the right and
     * that $jms_user is a row of this connection's review.
     *
     * @return string '' when stored, else why not
     */
    public static function decide(PluginIntegrasipamanConnection $connection, string $jms_user, string $decision, string $comment, int $users_id, string $now): string
    {
        global $DB;

        $comment = trim($comment);
        $error   = self::validateDecision($decision, $comment);
        if ($error !== '') {
            return $error;
        }

        $ok = $DB->insert(self::TABLE, [
            PluginIntegrasipamanConnection::FK => $connection->id(),
            'entities_id'   => $connection->entity(),
            'jms_user'      => mb_substr($jms_user, 0, 191),
            'decision'      => $decision,
            'comment'       => $comment,
            'users_id'      => $users_id,
            'date_creation' => $now,
        ]);

        return $ok ? '' : __('The decision could not be stored.', 'integrasipaman');
    }
}
