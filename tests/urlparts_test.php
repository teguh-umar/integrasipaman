<?php
// Standalone. Run: php glpi/plugins/integrasipaman/tests/urlparts_test.php
//
// 4.16.0-rc6: the JumpServer address is posted in three parts and rebuilt on
// the server, because the production WAF blocks a full "https://..." in a POST
// field (Attack ID 20000008, seen on Setup > Connection > Save).
error_reporting(E_ALL & ~E_DEPRECATED);
define('GLPI_ROOT', __DIR__);

require __DIR__ . '/../inc/urlparts.class.php';

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }
$U = 'PluginIntegrasipamanUrlParts';

// --- fromParts --------------------------------------------------------------
check($U::fromParts('https', 'pam.example.org', '') === 'https://pam.example.org', 'host only');
check($U::fromParts('http', '192.0.2.10', '8080') === 'http://192.0.2.10:8080', 'IP and port, http');
check($U::fromParts('https', 'pam.example.org/jms/', '') === 'https://pam.example.org/jms', 'host with a path (trailing slash dropped)');
check($U::fromParts('https', 'http://pam.example.org', '') === 'http://pam.example.org', 'a scheme typed in the host is tolerated and wins');
check($U::fromParts('https', '', '') === '', 'empty host and port: no address, as an empty field before');
check($U::fromParts('https', 'pam.example.org:8443', '') === 'https://pam.example.org:8443', 'a port in the host without a separate port');
check($U::fromParts('https', '2001:db8::5', '443') === 'https://[2001:db8::5]:443', 'IPv6 is bracketed');
foreach ([
    ['ftp', 'pam.example.org', '', 'an unknown protocol'],
    ['https', 'pam.example.org', '0', 'port 0'],
    ['https', 'pam.example.org', '70000', 'a port over 65535'],
    ['https', 'pam.example.org', 'abc', 'a non-numeric port'],
    ['https', 'pam.example.org:8443', '443', 'two ports'],
    ['https', '', '443', 'a port with no host'],
    ['https', 'user@pam.example.org', '', 'credentials in the host'],
    ['https', 'pam example.org', '', 'a space in the host'],
    ['https', 'a://b', '', 'a second scheme'],
] as [$s, $a, $p, $what]) {
    check($U::fromParts($s, $a, $p) === null, "rejected: $what");
}

// --- parts: the stored URL pre-fills the form --------------------------------
check($U::parts('https://paman.example.org/') === ['scheme' => 'https', 'address' => 'paman.example.org', 'port' => ''],
      'the VM value (trailing slash) splits into https / host / no port');
check($U::parts('http://192.0.2.10:8080/jms') === ['scheme' => 'http', 'address' => '192.0.2.10/jms', 'port' => '8080'],
      'http, a path and a port');
check($U::parts('') === ['scheme' => 'https', 'address' => '', 'port' => ''], 'nothing stored');
check($U::parts('pam.example.org')['address'] === 'pam.example.org', 'a stored value without scheme is kept in the host field');

// Round trip: what the form shows is what is saved again, so an untouched
// Save does not change the stored address (apart from the trailing slash,
// which JmsApi strips anyway with rtrim).
foreach (['https://paman.example.org', 'http://192.0.2.10:8080/jms', 'https://[2001:db8::5]:443'] as $url) {
    $p = $U::parts($url);
    check($U::fromParts($p['scheme'], $p['address'], $p['port']) === $url, "round trip $url");
}

// --- wiring: no full URL is posted by the Setup form ---------------------------
$config = (string) file_get_contents(__DIR__ . '/../inc/config.class.php');
$form   = (string) file_get_contents(__DIR__ . '/../front/config.form.php');
check(!str_contains($config, "Html::input('jumpserver_url', ") && !str_contains($config, 'name="jumpserver_url"'),
      'the Setup form no longer has a jumpserver_url field');
foreach (['jumpserver_url_scheme', 'jumpserver_url_address', 'jumpserver_url_port'] as $f) {
    check(str_contains($config, "Html::input('$f'") || str_contains($config, 'name="' . $f . '"'), "the form has $f");
}
check(str_contains($config, "addr.form.addEventListener('submit', strip, true)"),
      'a pasted https:// is moved to the protocol list before submit');
check(str_contains($form, "if (array_key_exists('jumpserver_url_address', \$_POST)) {")
      && str_contains($form, 'PluginIntegrasipamanUrlParts::fromParts('),
      'the save rebuilds the URL from the parts');
check(str_contains($form, "\$jumpserver_url = trim(\$_POST['jumpserver_url'] ?? '');"),
      'jumpserver_url stays accepted from a page rendered before rc6');

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
