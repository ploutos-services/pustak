<?php
/**
 * ask-box-signed-out-here — a reader whom the page lets in, and who is not signed in to this site, is given the way to the door.
 *
 * MODx shows a page to whoever is signed in to the manager on the same address (modX::getUser falls back to `mgr`), so the page was drawn
 * and both boxes answered "Sign in to ask" with nothing to press (the owner, 2027-01-01).
 *
 * No database and no MODx: the smallest MODx the two snippets touch. The signed-in reader is the control: the box itself is drawn.
 *
 *   php tests/ask-box-signed-out-here.php
 */
declare(strict_types=1);

$pass = 0; $fail = 0;
function check(bool $ok, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; } else { $fail++; echo "  FAIL  $label\n        " . substr($detail, 0, 400) . "\n"; }
}

class modX {
    const LOG_LEVEL_ERROR = 1;
    public $user; public $context; public $resource; public array $options; public array $logged = [];
    public function getOption($key, $from = null, $default = null) { return $this->options[$key] ?? $default; }
    public function makeUrl($id, $context = '', $args = '', $scheme = -1) { return "https://site.example/page-$id" . (is_array($args) ? '?' . http_build_query($args) : ''); }
    public function log($level, $said) { $this->logged[] = $said; }
}
class FakeUser {
    public function __construct(private array $in) {}
    public function isAuthenticated($context) { return in_array($context, $this->in, true); }
}
class FakeThing {
    public function __construct(private array $f) {}
    public function get($k) { return $this->f[$k] ?? null; }
}

function run_snippet(string $name, array $in, string $uri, array $options = []): array {
    $modx = new modX;
    $modx->options = $options + ['modxsearch.ask_url' => 'https://search.example/v1/ask', 'protected_page' => 5, 'login_page' => 7, 'site_url' => 'https://site.example/'];
    $modx->user = new FakeUser($in);
    $modx->context = new FakeThing(['key' => 'site']);
    $modx->resource = new FakeThing(['id' => 9]);
    $_SERVER['REQUEST_URI'] = $uri; $_SERVER['REQUEST_METHOD'] = 'GET'; $_SESSION = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $code = (string) preg_replace('#^<\?php#', '', (string) file_get_contents(__DIR__ . "/../common/snippets/$name.php"));
    return [(string) eval($code), $modx->logged];
}

[$out] = run_snippet('askPage', ['site'], '/mahal');
check(str_contains($out, 'name="question"') && !str_contains($out, 'has ended. <a'), 'askPage: signed in here, the box is drawn', $out);
[$out] = run_snippet('askPage', ['mgr'], '/mahal');
check(!str_contains($out, '<form') && str_contains($out, 'href="https://site.example/page-7?returnUrl=%2Fmahal"') && str_contains($out, '>Sign in</a>'), 'askPage: signed in to the manager alone, a button leads to the door and back', $out);
[$out] = run_snippet('askPage', ['mgr'], '//evil.example/x');
check(str_contains($out, 'returnUrl=%2F"'), 'askPage: the way back never leaves the site', $out);
[$out, $logged] = run_snippet('askPage', ['mgr'], '/mahal', ['login_page' => 0]);
check($out === '' && count($logged) === 1, 'askPage: a site with no sign-in page says so in the log', $out);
[$out] = run_snippet('folderSearch', ['mgr'], '/home?ask=what+is+new');
check(str_contains($out, '>Sign in</a>') && str_contains($out, rawurlencode('/home?ask=what+is+new')), 'folderSearch: the button keeps the question', $out);

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
