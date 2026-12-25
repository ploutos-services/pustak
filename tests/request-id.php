<?php
/**
 * request-id — one ID for each request: on the answer, on every line of the log, on the calls to other services and
 * on the card that refuses a reader; and who served it (region, host, process) in the log alone.
 *
 *   MODX_ROOT=<docroot> php tests/request-id.php
 *
 * This installation is served by PHP's own web server on a free port, so its log is a file this suite can read, on
 * any ground. Region and host are marker names: no answer may hold one. The site's own index.php answers first; then
 * a small page of this suite's starts the same MODX and does the four things a page can do with the ID.
 * READ-ONLY: no resource, setting or element is touched.
 */
const GIVEN = '0af7651916cd43dd8448eb211c80319c';
const SPAN = 'b7ad6b7169203331';

$root = rtrim(getenv('MODX_ROOT') ?: '', '/');
$lib = $root . '/core/components/pustak/lib';
if (!is_file("$root/index.php") || !is_file("$lib/Trace.php")) {
    fwrite(STDERR, "REFUSING TO RUN: no MODX with the class library at '$root' — set MODX_ROOT and deploy it first.\n");
    exit(2);
}
if (!extension_loaded('curl')) {
    fwrite(STDERR, "REFUSING TO RUN: this PHP has no curl.\n");
    exit(2);
}

$pass = $fail = 0;
function check(bool $ok, string $label, string $seen = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo $ok ? "  ok    $label\n" : "  FAIL  $label\n          " . substr($seen, 0, 400) . "\n";
}

$tmp = sys_get_temp_dir() . '/request-id-' . bin2hex(random_bytes(6));
mkdir($tmp, 0700);
$procs = [];
register_shutdown_function(static function () use ($tmp, &$procs): void {
    foreach ($procs as $p) { proc_terminate($p); proc_close($p); }
    foreach (array_reverse(glob("$tmp/{,*/}*", GLOB_BRACE)) as $f) { is_dir($f) ? @rmdir($f) : @unlink($f); }
    @rmdir($tmp);
});

/** Serve a folder; answers the address. */
function serve(string $folder, string $log): string
{
    global $procs;
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $at = stream_socket_get_name($s, false);
    fclose($s);
    $env = ['OTEL_RESOURCE_ATTRIBUTES' => 'cloud.region=region-marker,host.name=host-marker', 'PHP_CLI_SERVER_WORKERS' => '4'] + getenv();
    $procs[] = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=/dev/stderr', '-d', 'display_errors=0', '-d', 'output_buffering=0', '-S', $at, '-t', $folder],
        [['file', '/dev/null', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes, $folder, $env);
    for ($i = 0; $i < 100; $i++) {
        if ($c = @stream_socket_client("tcp://$at", $e, $m, 0.2)) { fclose($c); break; }
        usleep(50000);
    }
    return "http://$at";
}

/** [status, X-Request-ID, whole answer] */
function ask(string $url, array $headers = []): array
{
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 30, CURLOPT_HTTPHEADER => $headers]);
    $all = (string) curl_exec($c);
    $id = preg_match('/^X-Request-ID: (\S+)/mi', $all, $m) ? $m[1] : '';
    return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $id, $all];
}
$isId = static fn(string $s): bool => (bool) preg_match('/^(?!0{32})[0-9a-f]{32}$/D', $s);

echo "request-id — one ID for each request, and who served it in the log alone\n\n";

// ── the installation's own entry points ───────────────────────────────────────────────────────
$site = serve($root, "$tmp/site.log");
$answers = [
    'an address no site has' => ask("$site/index.php?secret=words"),
    'a name nobody serves' => ask("$site/index.php", ['X-Tenant: nosuch']),
    'the manager' => ask("$site/manager/index.php"),
];
foreach ($answers as $what => [$status, $id]) {
    check($isId($id), "$what answers $status with an X-Request-ID", $id);
}
check(ask("$site/index.php", ['traceparent: 00-' . GIVEN . '-' . SPAN . '-01'])[1] === GIVEN, "a caller's valid ID is kept");
foreach (['nonsense' => 'x', 'an all-zero ID' => '00-' . str_repeat('0', 32) . '-' . SPAN . '-01', 'capitals' => '00-' . strtoupper(GIVEN) . '-' . SPAN . '-01',
          'version ff' => 'ff-' . GIVEN . '-' . SPAN . '-01', 'version 00 with a tail' => '00-' . GIVEN . '-' . SPAN . '-01-more'] as $why => $bad) {
    $id = ask("$site/index.php", ["traceparent: $bad"])[1];
    check($isId($id) && $id !== GIVEN, "$why is replaced", $id);
}

// ── what a page does with it ──────────────────────────────────────────────────────────────────
mkdir("$tmp/www");
mkdir("$tmp/identity");
file_put_contents("$tmp/identity/cert.pem", 'x');
file_put_contents("$tmp/identity/key.pem", 'x');
file_put_contents("$tmp/www/page.php", '<?php
    require ' . var_export("$root/config.core.php", true) . ';
    require MODX_CORE_PATH . "vendor/autoload.php";
    $modx = new \MODX\Revolution\modX();
    $modx->initialize("mgr");
    require_once ' . var_export("$lib/StorageIdentity.php", true) . ';
    $modx->log(\MODX\Revolution\modX::LOG_LEVEL_ERROR, "request-id-suite marker\nsecond line");
    [, $opts] = \Pustak\Modx\StorageIdentity::curlOptions(' . var_export("$tmp/identity", true) . ');
    $card = $modx->runSnippet("unauthorizedNotice", ["loginResourceId" => 0]);   // sets the status, so nothing is printed before it
    echo "storage gets ", implode(",", $opts[CURLOPT_HTTPHEADER] ?? []), "\n", $card;
');
$page = serve("$tmp/www", "$tmp/page.log");
[$status, $id, $all] = $answers['a page'] = ask("$page/page.php?secret=words");
check($isId($id), "a page MODX starts on its own answers $status with the ID the plugin gave it", $all);
check((bool) preg_match('/storage gets traceparent: 00-' . ($id ?: 'none') . '-[0-9a-f]{16}-01\n/', $all), 'a call to storage carries the same ID', $all);
check($status === 403 && str_contains($all, 'Request ' . ($id ?: 'none') . '<'), 'the card that refuses a reader shows it', $all);

$ids = array_map(static fn(int $n): string => sprintf('%032x', $n), range(1, 12));
$multi = curl_multi_init();
$all12 = [];
foreach ($ids as $i) {
    $c = curl_init("$page/page.php");
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ["traceparent: 00-$i-" . SPAN . '-01']]);
    curl_multi_add_handle($multi, $all12[$i] = $c);
}
do { curl_multi_exec($multi, $running); curl_multi_select($multi, 0.2); } while ($running);
$own = array_filter($all12, static fn($c, $i): bool => substr_count((string) curl_multi_getcontent($c), $i) === 3, ARRAY_FILTER_USE_BOTH);
check(count($own) === 12, 'twelve at once each keep their own, in the header, the call and the card', count($own) . ' of 12');

// ── the log ───────────────────────────────────────────────────────────────────────────────────
usleep(300000);
$log = file_get_contents("$tmp/site.log") . file_get_contents("$tmp/page.log");
$served = 'span=[0-9a-f]{16} region=region-marker host=host-marker pid=\d+ thread=main ';
foreach ($answers as $what => [$status, $i]) {
    check((bool) preg_match('/\btrace=' . ($i ?: 'none') . " {$served}request GET \S+ $status \d+ms/", $log), "$what: one line in the log, with its ID and who served it", $log);
}
check((bool) preg_match("/\btrace=$id {$served}MODX \[ERROR\].*request-id-suite marker \| second line/", $log), 'a line MODX logs starts with it too', $log);
check(!preg_match('/^.*trace=.*secret/m', $log), 'no line of ours holds a query');
$told = implode('', array_column($answers, 2));
check(!preg_match('/region-marker|host-marker/', $told) && !str_contains($told, gethostname()), 'no answer names the region or the host');

// ── on the command line, the IDs alone ────────────────────────────────────────────────────────
$cli = shell_exec('TRACEPARENT=00-' . GIVEN . '-' . SPAN . '-01 OTEL_RESOURCE_ATTRIBUTES=host.name=host-marker ' . escapeshellarg(PHP_BINARY)
    . ' -r ' . escapeshellarg('require $argv[1]; \Pustak\Modx\Trace::start(); echo \Pustak\Modx\Trace::prefix();') . ' -- ' . escapeshellarg("$lib/Trace.php"));
check((bool) preg_match('/^trace=' . GIVEN . ' span=[0-9a-f]{16} $/D', (string) $cli), 'on the command line a line has the IDs and no host', (string) $cli);

// ── SEEN RED: the same refusal from a class library without Trace.php ─────────────────────────
mkdir("$tmp/bare");
foreach (['EdgeContext.php', 'no-one-here-20261012.html'] as $f) { copy("$lib/$f", "$tmp/bare/$f"); }
file_put_contents("$tmp/bare/index.php", '<?php namespace MODX\Revolution; class modContext {} class modX { function getCount() { return 0; } }
    $modx = new modX(); require __DIR__ . "/EdgeContext.php";');
[$status, $id] = ask(serve("$tmp/bare", "$tmp/bare.log") . '/index.php');
check($status === 404 && $id === '', 'seen red: without Trace.php the refusal still answers 404, and has no ID', "$status $id");

echo "\n  $pass passed, $fail failed\n";
exit($fail ? 1 : 0);
