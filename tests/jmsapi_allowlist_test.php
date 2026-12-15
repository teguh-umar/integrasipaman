<?php
// Standalone. Run: php glpi/plugins/integrasipaman/tests/jmsapi_allowlist_test.php
//
// 4.16.4-rc2: every JumpServer request is checked against GLPI's server-side URL
// allowlist (GLPI_SERVERSIDE_URL_ALLOWLIST, Toolbox::isUrlSafe()) on its scheme,
// host and path only, so a JumpServer behind a port keeps working under GLPI's
// default list (parime rule glpi-outgoing-http-without-url-allowlist).
error_reporting(E_ALL & ~E_DEPRECATED);
define('GLPI_ROOT', __DIR__);

class Toolbox
{
    public static array $seen = [];
    public static bool $answer = true;
    public static function isUrlSafe(string $url): bool { self::$seen[] = $url; return self::$answer; }
}

require __DIR__ . '/../inc/jmsapi.class.php';

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }
$J = 'PluginIntegrasipamanJmsApi';

// --- allowlistCopy (pure) ---------------------------------------------------
check($J::allowlistCopy('https://pam.example.org/api/v1/x/?limit=5') === 'https://pam.example.org/api/v1/x/', 'query dropped, path kept');
check($J::allowlistCopy('https://pam.example.org:8443/api/') === 'https://pam.example.org/api/', 'port dropped');
check($J::allowlistCopy('http://u:p@192.0.2.10:8080/a') === 'http://192.0.2.10/a', 'credentials and port dropped');
check($J::allowlistCopy('HTTPS://pam.example.org') === 'https://pam.example.org', 'scheme lower-cased, no path');
check($J::allowlistCopy('https://[2001:db8::5]:443/a') === 'https://[2001:db8::5]/a', 'IPv6 kept bracketed, port dropped');
check($J::allowlistCopy('ftp://pam.example.org/a') === null, 'non-http scheme refused');
check($J::allowlistCopy('/api/v1/x/') === null, 'no host refused');
check($J::allowlistCopy('') === null, 'empty refused');

// --- isUrlAllowed asks GLPI with the copy -----------------------------------
Toolbox::$seen = [];
Toolbox::$answer = true;
check($J::isUrlAllowed('https://pam.example.org:8443/api/v1/x/?offset=100') === true, 'allowed when GLPI accepts');
check(Toolbox::$seen === ['https://pam.example.org/api/v1/x/'], 'GLPI is asked about the copy without port or query');
Toolbox::$answer = false;
check($J::isUrlAllowed('https://pam.example.org/api/') === false, 'refused when GLPI refuses');
Toolbox::$seen = [];
check($J::isUrlAllowed('ftp://pam.example.org/') === false && Toolbox::$seen === [], 'a URL without a usable copy is refused without asking');

// --- wiring: both curl_init() calls are guarded and follow no redirect ------
$src = (string) file_get_contents(__DIR__ . '/../inc/jmsapi.class.php');
check(substr_count($src, 'curl_init()') === 2, 'two curl_init() call sites');
check(preg_match_all('/if \(!self::isUrlAllowed\(\$url\)\) \{.*?curl_init\(\);/s', $src) === 2, 'each curl_init() follows an isUrlAllowed($url) check');
check(substr_count($src, 'CURLOPT_FOLLOWLOCATION => false') === 2, 'both requests set CURLOPT_FOLLOWLOCATION false');
check(substr_count($src, 'CURLOPT_URL            => $url,') === 2, 'both requests send the URL that was checked');

exit($fails > 0 ? 1 : 0);
