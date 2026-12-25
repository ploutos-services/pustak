<?php
/**
 * security-line — the manager writes one line for each person's record it shows, changes or refuses (common/lib/SecurityLine.php).
 *
 *   MODX_ROOT=<docroot> php tests/security-line.php
 *
 * This installation is served by PHP's own web server on a free port, so its log is a file this suite can read. Two
 * accounts are made for the run and removed: one in Administrator, one in no group. A page of this suite's, in a folder
 * of its own on the second server, opens their manager session, so the door is not asked. Each arm asks the real
 * manager and the real connector. The last arm switches the plugin off: the line must be missing. BENCH ONLY.
 */
$root = rtrim(getenv('MODX_ROOT') ?: '', '/');
if (!is_file("$root/config.core.php") || !is_file("$root/core/components/pustak/lib/SecurityLine.php")) {
    fwrite(STDERR, "REFUSING TO RUN: no MODX with the class library at '$root' — set MODX_ROOT and deploy it first.\n");
    exit(2);
}
require "$root/config.core.php";
require MODX_CORE_PATH . 'vendor/autoload.php';
use MODX\Revolution\{modPlugin, modUser, modUserGroup, modUserGroupMember, modUserProfile, modX};
$modx = new modX();
$modx->initialize('mgr');
if (in_array((string) $modx->getOption('estate_env'), ['', 'production'], true)) {
    fwrite(STDERR, "REFUSING TO RUN: this ground does not say it is not production.\n");
    exit(2);
}
$plugin = $modx->getObject(modPlugin::class, ['name' => 'securityLine', 'disabled' => 0]);
$group = $modx->getObject(modUserGroup::class, ['name' => 'Administrator']);
if (!$plugin || !$group) {
    fwrite(STDERR, "REFUSING TO RUN: securityLine is not installed and enabled, or there is no Administrator group.\n");
    exit(2);
}
$pass = $fail = 0;
function check(bool $ok, string $label, string $seen = ''): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo $ok ? "  ok    $label\n" : "  FAIL  $label\n          " . substr($seen, -500) . "\n";
}

$run = bin2hex(random_bytes(5));
$tmp = sys_get_temp_dir() . "/security-line-$run";
mkdir("$tmp/www", 0700, true);
$procs = $people = [];
register_shutdown_function(static function () use ($modx, $plugin, $tmp, &$procs, &$people): void {
    foreach ($procs as $p) { proc_terminate($p); proc_close($p); }
    $modx->exec("UPDATE {$modx->getTableName(modPlugin::class)} SET disabled = 0 WHERE id = " . (int) $plugin->get('id'));
    foreach ($people as $u) {
        $modx->removeCollection(modUserGroupMember::class, ['member' => $u->get('id')]);
        $modx->removeCollection(modUserProfile::class, ['internalKey' => $u->get('id')]);
        $modx->removeCollection(modUser::class, ['id' => $u->get('id')]);
        $modx->exec("DELETE FROM {$modx->getTableName(\MODX\Revolution\modSession::class)} WHERE data LIKE '%security-line-suite|i:" . (int) $u->get('id') . ";%'");
    }
    $modx->cacheManager->refresh();
    foreach (array_reverse(glob("$tmp/{,*/}*", GLOB_BRACE)) as $f) { is_dir($f) ? @rmdir($f) : @unlink($f); }
    @rmdir($tmp);
});

function person(string $name, bool $admin): modUser
{
    global $modx, $people, $group, $run;
    $u = $modx->newObject(modUser::class);
    $u->fromArray(['username' => "$name-$run@example.test", 'active' => 1, 'password' => bin2hex(random_bytes(16))]);
    $p = $modx->newObject(modUserProfile::class);
    $p->fromArray(['email' => "$name-$run@example.test", 'fullname' => "Madeup Fullname $run", 'phone' => "555$run"]);
    $u->addOne($p);
    $u->save();
    $people[] = $u;
    if ($admin) {
        $m = $modx->newObject(modUserGroupMember::class);
        $m->fromArray(['user_group' => $group->get('id'), 'member' => $u->get('id'), 'role' => 2]);
        $m->save();
    }
    return $u;
}
function serve(string $folder, string $log): string
{
    global $procs;
    $s = stream_socket_server('tcp://127.0.0.1:0');
    $at = stream_socket_get_name($s, false);
    fclose($s);
    $procs[] = proc_open([PHP_BINARY, '-d', 'log_errors=1', '-d', 'error_log=/dev/stderr', '-d', 'display_errors=0', '-d', 'opcache.enable=0', '-S', $at, '-t', $folder],
        [['file', '/dev/null', 'r'], ['file', $log, 'a'], ['file', $log, 'a']], $pipes, $folder, getenv());
    for ($i = 0; $i < 100; $i++) {
        if ($c = @stream_socket_client("tcp://$at", $e, $m, 0.2)) { fclose($c); break; }
        usleep(50000);
    }
    return "http://$at";
}
/** [status, body, the security lines of this one request] */
function ask(string $url, string $cookie = '', ?array $post = null): array
{
    global $log;
    $trace = bin2hex(random_bytes(16));
    $c = curl_init($url);
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_COOKIE => $cookie,
        CURLOPT_HTTPHEADER => ["traceparent: 00-$trace-b7ad6b7169203331-01"]] + ($post === null ? [] : [CURLOPT_POSTFIELDS => http_build_query($post)]));
    $body = (string) curl_exec($c);
    usleep(250000);
    preg_match_all("/trace=$trace .*?(security who=.*)$/m", (string) file_get_contents($log), $m);
    return [(int) curl_getinfo($c, CURLINFO_RESPONSE_CODE), $body, $m[1]];
}

echo "security-line — who was shown whose record in the manager\n\n";
$admin = person('admin', true);
$plain = person('plain', false);
$seen = (int) $plain->get('id');
$log = "$tmp/site.log";
$site = serve($root, $log);
file_put_contents("$tmp/www/in.php", '<?php
    require ' . var_export("$root/config.core.php", true) . ';
    require MODX_CORE_PATH . "vendor/autoload.php";
    $modx = new \MODX\Revolution\modX();
    $modx->initialize("mgr");
    $u = $modx->getObject(\MODX\Revolution\modUser::class, (int) $_GET["id"]);
    $_SESSION["pustak.admin_door"] = $_SESSION["security-line-suite"] = (int) $u->get("id");
    $modx->user = $u;
    $u->addSessionContext("mgr");
    echo json_encode([session_name() . "=" . session_id(), $u->getUserToken("mgr")]);
');
$in = serve("$tmp/www", "$tmp/in.log");
[$cookie, $token] = json_decode(ask("$in/in.php?id=" . $admin->get('id'))[1], true) ?: ['', ''];
[$cookie2, $token2] = json_decode(ask("$in/in.php?id=$seen")[1], true) ?: ['', ''];
$who = $admin->get('username');
$line = static fn(string $w, string $act, string $id, string $answer, int $status): string =>
    "security who=$w act=$act tenant=- kind=person id=$id whose=$id answer=$answer status=$status";
$one = static function (array $got, string $want, string $label): void {
    check($got[2] === [$want], $label, "status $got[0]; lines " . json_encode($got[2]) . '; body ' . substr($got[1], 0, 200));
};
$connector = "$site/connectors/index.php";

$got = ask("$site/manager/index.php?a=security/user/update&id=$seen", $cookie);
$one($got, $line($who, 'open', (string) $seen, 'given', 200), "a person's page opened gives one line");
$got = ask($connector, $cookie, ['action' => 'Security/User/Get', 'id' => $seen, 'HTTP_MODAUTH' => $token]);
check(str_contains($got[1], "555$run"), 'the connector hands the record out', $got[1]);
$one($got, $line($who, 'open', (string) $seen, 'given', 200), '...and gives one line, with nothing of what it handed out');
$one(ask($connector, $cookie, ['action' => 'security/user/getList', 'HTTP_MODAUTH' => $token]), $line($who, 'open', 'list', 'given', 200), 'the list of people gives one line, asked in the shorter spelling');
$one(ask($connector, $cookie, ['action' => 'Security/User/DeactivateMultiple', 'users' => (string) $seen, 'HTTP_MODAUTH' => $token]), $line($who, 'change', (string) $seen, 'given', 200), 'a change gives one line');
$one(ask($connector, '', ['action' => 'Security/User/Get', 'id' => $seen]), $line('-', 'open', (string) $seen, 'refused', 401), 'a visitor nobody signed in is refused, and it is written');
$got = ask($connector, $cookie2, ['action' => 'Security/User/Get', 'id' => $admin->get('id'), 'HTTP_MODAUTH' => $token2]);
check(count($got[2]) === 1 && str_contains($got[2][0], ' id=' . $admin->get('id') . ' ') && str_contains($got[2][0], 'answer=refused') && !str_contains($got[1], "555$run"),
    'a person who may not is refused, and it is written', json_encode($got));
check(ask($connector, $cookie, ['action' => 'System/ContentType/GetList', 'HTTP_MODAUTH' => $token])[2] === [], 'a request about no person gives no line');
check(!preg_match("/security who=.*(Madeup|555$run)/", (string) file_get_contents($log)), 'no line holds a name or a telephone number');

$plugin->set('disabled', 1);
$plugin->save();
$modx->cacheManager->refresh();
$got = ask($connector, $cookie, ['action' => 'Security/User/Get', 'id' => $seen, 'HTTP_MODAUTH' => $token]);
check($got[2] === [] && str_contains($got[1], "555$run"), 'seen red: with the plugin off the record is handed out and there is no line', json_encode($got));

$prefix = (string) $modx->getOption('table_prefix');
$listed = array_filter(array_map(static fn(string $l): string => $l === '' || $l[0] === '#' ? '' : strtok($l, ' '), file(dirname(__DIR__) . '/setup/sensitive-tables.txt', FILE_IGNORE_NEW_LINES)));
$have = $modx->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$absent = array_diff(array_map(static fn(string $t): string => $prefix . $t, $listed), $have);
check($listed && !$absent, count($listed) . ' tables are listed as sensitive (setup/sensitive-tables.txt) and each is in the database', implode(' ', $absent));

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
