<?php
// Standalone. Run: php glpi/plugins/integrasipaman/tests/wafhex_test.php
//
// 4.16.0-rc7: the Risk Rules lists are posted hex-encoded so the production
// WAF never sees the shell commands they hold (Save was blocked as soon as a
// connection kept its own risk rules, which is when the lists are posted).
error_reporting(E_ALL & ~E_DEPRECATED);
define('GLPI_ROOT', __DIR__);

require __DIR__ . '/../inc/wafhex.class.php';

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }
$W = 'PluginIntegrasipamanWafHex';

// What the browser sends: TextEncoder bytes as two-digit lowercase hex = bin2hex().
$keywords   = "passwd\nrm -rf\ndd if=\nnet user\ndel /f\nsu ";      // trailing space is significant
$categories = "Privilege Escalation: sudo, su \nAkun – Ubah: chage";  // non-ASCII survives
$post = [
    'update'                         => '1',
    'jumpserver_risk_keywords__hex'  => bin2hex($keywords),
    'jumpserver_command_categories__hex' => strtoupper(bin2hex($categories)),
    'jumpserver_shared_session_note__hex' => '',
    'jumpserver_url_address'         => 'pam.example.org',
];
$bad = $W::decode($post);
check($bad === [], 'valid hex decodes without error');
check(($post['jumpserver_risk_keywords'] ?? null) === $keywords, 'keywords come back byte for byte, trailing "su " included');
check(($post['jumpserver_command_categories'] ?? null) === $categories, 'upper-case hex and non-ASCII text decode');
check(($post['jumpserver_shared_session_note'] ?? null) === '', 'an empty list decodes to empty (the operator cleared it)');
check(!array_key_exists('jumpserver_risk_keywords__hex', $post) && !array_key_exists('jumpserver_command_categories__hex', $post),
      'the __hex fields are removed after decoding');
check($post['jumpserver_url_address'] === 'pam.example.org' && $post['update'] === '1', 'other fields are untouched');

// Only known fields: no way to set a field the form does not have.
$post = ['jumpserver_url__hex' => bin2hex('https://evil.example'), 'glpi_x__hex' => '41'];
$bad  = $W::decode($post);
check($post === [] && $bad === [], 'an unknown <name>__hex is dropped, not decoded');

// Hex wins over raw of the same name (an old raw value never overrides).
$post = ['jumpserver_admin_users' => 'raw', 'jumpserver_admin_users__hex' => bin2hex('decoded')];
$W::decode($post);
check($post['jumpserver_admin_users'] === 'decoded', 'the hex value wins over a raw one');

// Broken input is reported, and the field is left out (nothing half-saved).
foreach (['abc' => 'odd length', 'zz' => 'not hex', 'c328' => 'invalid UTF-8'] as $hex => $what) {
    $post = ['jumpserver_command_categories' => 'keep?', 'jumpserver_command_categories__hex' => $hex];
    $bad  = $W::decode($post);
    check($bad === ['jumpserver_command_categories'] && !array_key_exists('jumpserver_command_categories', $post),
          "rejected: $what");
}

// --- wiring ---------------------------------------------------------------
$config = (string) file_get_contents(__DIR__ . '/../inc/config.class.php');
$form   = (string) file_get_contents(__DIR__ . '/../front/config.form.php');
check(str_contains($config, 'spellcheck="false" data-waf-hex="1">'), 'the Risk Rules textareas are marked for hex posting');
check(str_contains($config, "form.querySelectorAll('textarea[data-waf-hex]')")
      && str_contains($config, "h.name = ta.name + '__hex';")
      && str_contains($config, 'ta.disabled = true;'),
      'on submit each marked textarea is posted as <name>__hex and itself not posted');
check(str_contains($config, "if (ta.disabled || !ta.name) { return; }"),
      'a disabled (inherited) list is still not posted at all');
check(str_contains($config, "window.addEventListener('pageshow'"), 'a page restored by Back gets its textareas back');
$dec   = strpos($form, 'PluginIntegrasipamanWafHex::decode($_POST);');
$first = strpos($form, "\$jumpserver_risk_keywords          = trim(\$_POST['jumpserver_risk_keywords']");
check($dec !== false && $first !== false && $dec < $first, 'the save decodes before it reads any list');
foreach ($W::FIELDS as $f) {
    check(preg_match("/^\s*'$f'\s*=>\s*\[__\(/m", $config) === 1, "$f is one of the marked Risk Rules textareas");
}

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
