<?php
// Standalone. Run: php glpi/plugins/integrasipaman/tests/reeval_get_test.php
//
// 4.16.0-rc5: front/reeval.php opened by GET (a reload of the result page, a
// bookmark, or the login redirect after an expired session) went to GLPI 11's
// BadRequest error page. It must send the user back to Setup instead, and
// still run nothing.
error_reporting(E_ALL & ~E_DEPRECATED);

$fails = 0;
function check($cond, $msg) { global $fails; echo ($cond ? "PASS " : "FAIL ") . $msg . "\n"; if (!$cond) $fails++; }

$src   = (string) file_get_contents(__DIR__ . '/../front/reeval.php');
$guard = strpos($src, "if ((\$_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {");
// The first real call (the header comment also names evaluateStale()).
$work  = strpos($src, 'PluginIntegrasipamanCorrelation::resolveAll(10.0);');
$redir = strpos($src, "Html::redirect(Plugin::getWebDir('integrasipaman') . '/front/config.form.php');");

check(!str_contains($src, 'displayErrorAndDie'), 'a GET no longer ends on the BadRequest error page');
check($guard !== false && $redir !== false && $guard < $redir && $redir - $guard < 600,
      'a GET redirects to Setup inside the POST guard');
check($redir !== false && $work !== false && $redir < $work, 'the redirect comes before any work, so a GET runs nothing');
check(strpos($src, 'Session::checkRight(PluginIntegrasipamanProfile::RIGHT_CONFIG, UPDATE);') < $guard,
      'the right is still checked first');

echo $fails === 0 ? "\nALL PASS\n" : "\n$fails FAILURE(S)\n";
exit($fails === 0 ? 0 : 1);
