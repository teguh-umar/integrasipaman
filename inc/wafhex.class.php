<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * 4.16.0-rc7: the Setup page posts its Risk Rules lists hex-encoded
 * (<name>__hex), because those lists hold shell commands ("rm -rf",
 * "dd if=", "net user", ...) and the production WAF blocks a POST that
 * carries them (Attack ID 20000008, seen when a connection keeps its own
 * risk rules, which is when the lists are posted). This decodes them back
 * into $_POST before the save controller reads it.
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die('Sorry. You can not access this file directly');
}

class PluginIntegrasipamanWafHex
{
    public const SUFFIX = '__hex';

    /**
     * The fields that may arrive hex-encoded. Only these are decoded: an
     * unknown <name>__hex is dropped, so the encoding opens no way to set a
     * field the form does not have.
     */
    public const FIELDS = [
        'jumpserver_risk_keywords',
        'jumpserver_admin_users',
        'jumpserver_production_ip_prefixes',
        'jumpserver_development_ip_prefixes',
        'jumpserver_command_categories',
        'jumpserver_shared_session_note',
        'jumpserver_direct_access_note',
    ];

    /**
     * Replace each allowed <name>__hex by <name> with the decoded text, and
     * remove every <name>__hex. A hex field wins over a raw one of the same
     * name.
     *
     * @param array<string,mixed> $post
     * @return list<string> fields whose hex was not valid UTF-8 text (left out of $post)
     */
    public static function decode(array &$post): array
    {
        $bad = [];
        foreach (array_keys($post) as $key) {
            if (!is_string($key) || !str_ends_with($key, self::SUFFIX)) {
                continue;
            }
            $value = $post[$key];
            unset($post[$key]);

            $field = substr($key, 0, -strlen(self::SUFFIX));
            if (!in_array($field, self::FIELDS, true)) {
                continue;
            }
            $hex = is_string($value) ? strtolower($value) : null;
            if ($hex === null || (strlen($hex) % 2) !== 0 || ($hex !== '' && !ctype_xdigit($hex))) {
                $bad[] = $field;
                unset($post[$field]);
                continue;
            }
            $text = $hex === '' ? '' : hex2bin($hex);
            // preg //u fails on invalid UTF-8 (no mbstring dependency).
            if ($text === false || preg_match('//u', $text) !== 1) {
                $bad[] = $field;
                unset($post[$field]);
                continue;
            }
            $post[$field] = $text;
        }

        return $bad;
    }
}
