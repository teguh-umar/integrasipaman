<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * 4.16.0-rc4: JumpServer command groups (ACL > Command groups) offered as
 * command categories on Setup > Risk Rules. JumpServer gives a command record
 * no category of its own, so the plugin keeps categorising; this only fills
 * the category list from the groups the PAMAN team already maintains.
 *
 * The import fills the textarea and the operator saves it. Nothing is synced
 * in the background: the list on the Setup page stays the one source the
 * evaluator reads, and an edited group in PAMAN changes nothing until someone
 * imports it again.
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die('Sorry. You can not access this file directly');
}

class PluginIntegrasipamanCommandGroups
{
    /** JumpServer v3+ (the plugin already uses v3 paths such as assets/hosts). */
    public const PATH = '/api/v1/acls/command-groups/';

    /** The category list stores a name of at most this many characters. */
    public const NAME_MAX = 32;

    /**
     * Command groups as category lines, "Name: command1, command2".
     *
     * Not converted, and reported in 'skipped':
     * - a regex group: categories match plain text, and a pattern read as
     *   text would match almost nothing, or the wrong thing;
     * - a group with no usable command;
     * - a group whose name is already a category (case ignored), so an
     *   operator's own line is never replaced or duplicated.
     * A command holding a comma cannot be written in the list format, so it
     * is left out of its group and counted.
     *
     * @param array<int,mixed> $groups         raw API entries
     * @param array<int,string> $existing_names category names already in the list
     * @return array{lines: list<string>, skipped: list<string>, commas: int}
     */
    public static function toCategoryLines(array $groups, array $existing_names = []): array
    {
        $taken = [];
        foreach ($existing_names as $name) {
            $taken[mb_strtolower(trim((string) $name))] = true;
        }

        $lines   = [];
        $skipped = [];
        $commas  = 0;

        foreach ($groups as $group) {
            if (!is_array($group)) {
                continue;
            }

            // A name may not hold the first colon: the list splits on it.
            $name = trim(str_replace(':', ' -', (string) ($group['name'] ?? '')));
            $name = trim(mb_substr($name, 0, self::NAME_MAX));
            if ($name === '') {
                continue;
            }

            // DRF serialises a choice as {"value": ..., "label": ...}; older
            // builds send the bare value.
            $type = $group['type'] ?? 'command';
            $type = mb_strtolower((string) (is_array($type) ? ($type['value'] ?? '') : $type));
            if ($type === 'regex') {
                $skipped[] = sprintf(__('%s (regular expression)', 'integrasipaman'), $name);
                continue;
            }

            if (isset($taken[mb_strtolower($name)])) {
                $skipped[] = sprintf(__('%s (already in the list)', 'integrasipaman'), $name);
                continue;
            }

            $commands = [];
            foreach (preg_split('/\r\n|\r|\n/', (string) ($group['content'] ?? '')) ?: [] as $raw) {
                $cmd = trim($raw);
                if ($cmd === '' || $cmd[0] === '#') {
                    continue;
                }
                if (str_contains($cmd, ',')) {
                    $commas++;
                    continue;
                }
                // The first spelling stays; a case-only repeat adds nothing.
                $commands[mb_strtolower($cmd)] ??= $cmd;
            }

            if ($commands === []) {
                $skipped[] = sprintf(__('%s (no command)', 'integrasipaman'), $name);
                continue;
            }

            $taken[mb_strtolower($name)] = true;
            $lines[] = $name . ': ' . implode(', ', array_values($commands));
        }

        return ['lines' => $lines, 'skipped' => $skipped, 'commas' => $commas];
    }

    /**
     * The command groups of one connection's JumpServer, or null when it
     * cannot be reached or has no credentials.
     *
     * @return array<int,mixed>|null
     */
    public static function fetch(PluginIntegrasipamanConnection $connection): ?array
    {
        [$base_url, $access_key_id, $access_key_secret, $org_id] = $connection->credentials();
        if ($base_url === '' || $access_key_id === '' || $access_key_secret === '') {
            return null;
        }

        require_once __DIR__ . '/jmsapi.class.php';

        return PluginIntegrasipamanJmsApi::signedGet(self::PATH, $base_url, $access_key_id, $access_key_secret, $org_id);
    }
}
