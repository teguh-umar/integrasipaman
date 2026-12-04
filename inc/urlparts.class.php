<?php

/**
 * -------------------------------------------------------------------------
 * JumpServer Integration Dashboard plugin for GLPI
 * -------------------------------------------------------------------------
 * 4.16.0-rc6: the JumpServer address is typed in three parts (protocol, host
 * with an optional path, port) and rebuilt here, so the Setup form never posts
 * a full URL. The production WAF read "https://..." in the jumpserver_url
 * field as a remote file inclusion (Attack ID 20000008) and blocked Save.
 * Same fix as githubrepos 0.1.1-rc2 and dockerinventory #143 (suite WAF rule,
 * docs/waf-firewall-cases-2026-11-25.md).
 * -------------------------------------------------------------------------
 */

if (!defined('GLPI_ROOT')) {
    die('Sorry. You can not access this file directly');
}

class PluginIntegrasipamanUrlParts
{
    public const SCHEMES = ['https', 'http'];

    /**
     * The URL from its parts, or null when they do not make one. An empty host
     * gives '' (no address, as an empty URL field did before). A scheme typed
     * at the start of the host is tolerated.
     */
    public static function fromParts(string $scheme, string $address, string $port): ?string
    {
        $scheme  = strtolower(trim($scheme));
        $address = trim($address);
        $port    = trim($port);
        if ($address === '') {
            return $port === '' ? '' : null;
        }
        if (preg_match('#^(https?)://#i', $address, $m) === 1) {
            $scheme  = strtolower($m[1]);
            $address = substr($address, strlen($m[0]));
        }
        if (!in_array($scheme, self::SCHEMES, true)
            || $address === ''
            || str_contains($address, '://')
            || preg_match('/[\s@?#\\\\]/', $address) === 1
            || ($port !== '' && (preg_match('/^[1-9][0-9]{0,4}$/', $port) !== 1 || (int) $port > 65535))
        ) {
            return null;
        }

        $slash = strpos($address, '/');
        $host  = $slash === false ? $address : substr($address, 0, $slash);
        $path  = $slash === false ? '' : rtrim(substr($address, $slash), '/');
        if ($host === '') {
            return null;
        }
        // An IPv6 address without brackets (two or more colons) gets them.
        if (substr_count($host, ':') > 1 && !str_starts_with($host, '[')) {
            $host = '[' . $host . ']';
        }
        if ($port !== '') {
            // A port written in the host is accepted only without a separate one.
            if (preg_match('/:[0-9]+$/', $host) === 1) {
                return null;
            }
            $host .= ':' . $port;
        }

        $url = $scheme . '://' . $host . $path;

        return filter_var($url, FILTER_VALIDATE_URL) === false ? null : $url;
    }

    /**
     * A stored URL split for the form. An address that does not parse goes
     * into the host field as it is, so nothing typed before is lost.
     *
     * @return array{scheme: string, address: string, port: string}
     */
    public static function parts(string $url): array
    {
        $url = trim($url);
        if ($url === '') {
            return ['scheme' => 'https', 'address' => '', 'port' => ''];
        }
        $p = parse_url($url);
        if (!is_array($p) || ($p['host'] ?? '') === '') {
            return ['scheme' => 'https', 'address' => preg_replace('#^https?://#i', '', $url), 'port' => ''];
        }

        return [
            'scheme'  => strtolower((string) ($p['scheme'] ?? '')) === 'http' ? 'http' : 'https',
            'address' => $p['host'] . rtrim((string) ($p['path'] ?? ''), '/'),
            'port'    => isset($p['port']) ? (string) $p['port'] : '',
        ];
    }
}
