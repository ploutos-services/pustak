<?php
declare(strict_types=1);
// A feed of places and lines is drawn as a map, and as nothing else.
//   php tests/networkMap.php            the checks
//   php tests/networkMap.php --draw     the example's markup, to look at in a browser
$pass = 0; $fail = 0;
function check(bool $ok, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($detail !== '') echo '        ' . substr($detail, 0, 1500) . "\n"; }
}
class StubResource { public function get($k) { return $k === 'content' ? '' : null; } public $id = 1; }
class StubModx {
    public $resource; public $user = null; public $context = null;
    public function __construct() { $this->resource = new StubResource(); }
    public function getOption($key, $props = null, $default = null) { return is_array($props) && isset($props[$key]) ? $props[$key] : $default; }
    public function log($level, $msg) { }
    public function runSnippet($name, $scriptProperties = []) {
        $modx = $this;
        $code = (string) file_get_contents(dirname(__DIR__) . "/common/snippets/$name.php");
        extract($scriptProperties);
        return (string) eval($code);
    }
}
$draw = function (array $doc): string { return (new StubModx())->runSnippet('tableRenderer', ['json' => json_encode($doc), 'class' => 'estate-top']); };

// Made-up places: the drawing knows none, and the real map is not kept in a test.
$places = [];
foreach (['a' => 'Alpha', 'b' => 'Bravo', 'c' => 'Charlie', 'd' => 'Delta', 'e' => 'Echo', 'f' => 'Foxtrot'] as $k => $l) {
    $places[] = ['key' => $k, 'label' => $l, 'country' => 'Country ' . strtoupper($k)];
}
$line = function (string $f, string $t, array $more = []): array { return $more + ['from' => $f, 'to' => $t, 'kind' => 'WireGuard', 'state' => 'up']; };
$doc = ['title' => 'Network', 'generated' => '2026-01-01T00:00:00Z', 'places' => $places, 'lines' => [
    $line('a', 'b'), $line('a', 'c'), $line('a', 'd', ['state' => 'down']), $line('b', 'c'), $line('b', 'd', ['state' => 'undeclared']), $line('c', 'd'),
    $line('e', 'b', ['dials' => 'e', 'state' => 'not-measured']), $line('f', 'b', ['dials' => 'f']),
    $line('f', 'b', ['kind' => 'Tailscale', 'road' => 'second', 'dials' => 'f']), $line('f', 'e', ['dials' => 'f', 'count' => 4, 'up' => 3])]];
// Addresses and a hub, all from the feed.
$rich = $doc; $rich['places'][0]['addresses'] = [['ip' => '192.0.2.1', 'fixed' => true]]; $rich['places'][1]['addresses'] = [['ip' => '198.51.100.7', 'fixed' => true], ['ip' => '198.51.100.8']];
$rich['places'][5] += ['incoming' => false, 'addresses' => [['ip' => '203.0.113.9', 'fixed' => false]]];
$rich['places'][] = ['key' => 'h', 'label' => 'Tailscale', 'hub' => true];
$rich['lines'] = array_values(array_filter($rich['lines'], function ($l) { return $l['kind'] !== 'Tailscale'; }));
foreach (['a' => 3, 'b' => 2, 'f' => 2] as $k => $c) { $rich['lines'][] = $line($k, 'h', ['kind' => 'Tailscale', 'count' => $c, 'state' => 'not-measured', 'road' => 'second']); }
// Three homes and three clouds.
$both = $rich; foreach (['home', 'home', 'cloud', 'cloud', 'cloud', 'home'] as $i => $st) { $both['places'][$i]['stands'] = $st; }
if (($argv[2] ?? '') === 'both') { echo $draw($both); exit; }
if (($argv[1] ?? '') === '--draw') { echo $draw(($argv[2] ?? '') === 'rich' ? $rich : $doc); exit; }

$out = $draw($doc);
preg_match_all('/data-line="([^"]+)" data-state="([^"]+)"/', $out, $m, PREG_SET_ORDER);
$got = array_map(function ($x) { return $x[1]; }, $m);
$want = array_map(function ($l) { return $l['from'] . ' ' . $l['to']; }, $doc['lines']);
check($got === $want, 'every line of the feed is drawn, once', json_encode($got));
check(preg_match_all('/data-place="/', $out) === 6, 'every place is drawn');
check(strpos($out, '<table') === false, 'there is no table: the map is the page');
check(strpos($out, 'data-line="f e" data-state="part"') !== false && strpos($out, '>3 of 4<') !== false, 'three of four shows as such');
check(strpos($out, '>not working<') !== false && strpos($out, '>not declared<') !== false, 'a line that is wrong says so in words on the map');

$one = function (array $l) use ($draw, $places): string { return $draw(['places' => $places, 'lines' => [$l]]); };
check(strpos($one(['from' => 'a', 'to' => 'b']), 'data-state="not-measured"') !== false, 'a line with no state is not measured');
$odd = $one($line('a', 'b', ['state' => 'wobbly']));
check(strpos($odd, 'data-state="not-measured"') !== false && strpos($odd, 'not measured yet') !== false, 'a state the map does not know counts as not measured');
check(strpos($one($line('a', 'b')), 'not measured') === false, 'and a line that works is not said to be unmeasured');
check(substr_count($one($line('a', 'b', ['count' => 4, 'up' => 4])), 'stroke-width="6"') === 6, 'four lines are four strands, and two in the key');
check(strpos($one($line('a', 'b', ['count' => 4, 'up' => 0])), 'data-state="down"') !== false, 'none of four is not working');
$lost = $one($line('a', 'z'));
check(strpos($lost, 'Not on the map') !== false && strpos($lost, 'a to z') !== false && strpos($lost, 'data-line=') === false, 'a line to an unknown place is named, not dropped', $lost);
check(strpos($out, 'Not on the map') === false, 'and nothing is named when every line is drawn');
$evil = $one($line('a', 'b', ['kind' => '<script>x</script>']));
check(strpos($evil, '<script>') === false, 'a value is text, never markup');

// No line passes behind a third place: 2 to 6 places with every pair joined, and 9 in a hub with a ring.
$bad = []; $sets = [];
for ($n = 2; $n <= 6; $n++) { for ($i = 0; $i < $n; $i++) { for ($j = 0; $j < $i; $j++) { $sets[$n][] = [$j, $i]; } } }
for ($i = 1; $i < 9; $i++) { $sets[9][] = [0, $i]; $sets[9][] = [$i, $i % 8 + 1]; }
foreach ($sets as $n => $set) {
    $ps = []; for ($i = 0; $i < $n; $i++) { $ps[] = ['key' => "p$i", 'label' => "P$i"]; }
    $o = $draw(['places' => $ps, 'lines' => array_map(function ($x) use ($line) { return $line("p$x[0]", "p$x[1]"); }, $set)]);
    preg_match_all('/data-place="(\w+)"><rect x="([-\d.]+)" y="([-\d.]+)" width="([\d.]+)" height="([\d.]+)"/', $o, $b, PREG_SET_ORDER);
    preg_match_all('/data-line="(\w+) (\w+)".*?<path d="M([-\d.]+) ([-\d.]+) Q([-\d.]+) ([-\d.]+) ([-\d.]+) ([-\d.]+)"/', $o, $q, PREG_SET_ORDER);
    if (count($b) !== $n || count($q) !== count($set)) { $bad[] = "$n: not read"; }
    foreach ($q as $l) { foreach ($b as $r) {
        if ($r[1] === $l[1] || $r[1] === $l[2]) { continue; }
        for ($t = 0; $t <= 1; $t += 0.01) {
            $x = (1 - $t) ** 2 * $l[3] + 2 * $t * (1 - $t) * $l[5] + $t * $t * $l[7]; $y = (1 - $t) ** 2 * $l[4] + 2 * $t * (1 - $t) * $l[6] + $t * $t * $l[8];
            if ($x > $r[2] && $x < $r[2] + $r[4] && $y > $r[3] && $y < $r[3] + $r[5]) { $bad[] = "$n: $l[1]-$l[2] behind $r[1]"; break; }
        }
    } }
}
check($bad === [], 'no line passes behind a third place', implode('; ', $bad));
$empty = $draw($doc + ['columns' => [], 'rows' => [], 'notes' => ['A note of the feed']]);
check(substr_count($empty, 'data-line=') === count($doc['lines']), 'a feed whose columns and rows are empty is drawn as a map too');
$shut = $places; $shut[5]['incoming'] = false; $shut[4]['incoming'] = true;
$shutMap = $draw(['places' => $shut] + $doc);
check(substr_count($shutMap, 'nothing comes in') === 1 && preg_match('/data-place="f"><rect[^>]*fill="#5f3dc4"/', $shutMap) === 1, 'a place the feed says nothing comes in to is shaded and says so');
check(strpos($out, 'nothing comes in') === false && strpos($out, '#5f3dc4') === false, 'and no place is shaded when the feed does not say it');
$rm = $draw($rich);
// No label covers a building or another label.
$over = [];
foreach (['plain' => $out, 'full' => $rm, 'homes and clouds' => $draw($both)] as $which => $svg) {
    preg_match_all('/<rect x="([-\d.]+)" y="([-\d.]+)" width="([\d.]+)" height="28" rx="6"/', $svg, $t, PREG_SET_ORDER);
    preg_match_all('/data-place="\w+"[^>]*><rect x="([-\d.]+)" y="([-\d.]+)" width="([\d.]+)" height="([\d.]+)"/', $svg, $b, PREG_SET_ORDER);
    $all = array_merge(array_map(function ($x) { return $x + [4 => 28]; }, $t), $b);
    foreach ($t as $i => $x) { foreach ($all as $j => $y) {
        if ($i !== $j && $x[1] < $y[1] + $y[3] && $y[1] < $x[1] + $x[3] && $x[2] < $y[2] + $y[4] && $y[2] < $x[2] + 28) { $over[] = "$which $i/$j"; }
    } }
    if (count($t) < 3) { $over[] = "$which: labels not read"; }
}
// Nothing is cut off at the edge, with the longest address there is on every building.
$long = $rich; foreach ($long['places'] as $i => $p) { if (empty($p['hub'])) { $long['places'][$i]['addresses'] = [['ip' => '255.255.255.255', 'fixed' => false]]; } }
$cut = [];
foreach ([$rm, $draw($long), $draw($both)] as $svg) {
    preg_match('/<svg[^>]* width="([\d.]+)" height="([\d.]+)"/', $svg, $z);
    preg_match_all('/<rect x="([-\d.]+)" y="([-\d.]+)" width="([\d.]+)" height="([\d.]+)"/', $svg, $b, PREG_SET_ORDER);
    foreach ($b as $x) { if ($x[1] < 0 || $x[2] < 0 || $x[1] + $x[3] > $z[1] || $x[2] + $x[4] > $z[2] - 45) { $cut[] = "$x[1],$x[2] $x[3]x$x[4]"; } }
}
check($cut === [] && count($b) > 50, 'nothing is cut off at the edge or runs into the key', implode('; ', $cut));
check($over === [], 'no label covers a building or another label', implode(', ', $over));
check(strpos($out, 'solid: working') !== false && strpos($one(['from' => 'a', 'to' => 'b']), 'solid: working') === false, 'the key says what a solid line means, only when a line is measured');
check(strpos($rm . $out, 'opened from') === false && strpos($rm . $out, 'rotate(') === false, 'there are no arrows');
check(strpos($rm, '>192.0.2.1 fixed<') !== false && strpos($rm, '>203.0.113.9 changes<') !== false && strpos($rm, '>198.51.100.8<') !== false, 'an address says fixed or changes, and neither when the feed does not say');
check(preg_match('/data-place="h"><rect[^>]*rx="22"/', $rm) === 1 && substr_count($rm, 'data-line="') === 12, 'a hub is a sign with a line from each place on it');
check(strpos($rm, 'only main way to Echo and Foxtrot') !== false, 'a hub does not hide whose main way a place is');
$dep = $draw(['places' => $places, 'lines' => [$line('a', 'b'), $line('a', 'c'), $line('b', 'c'), $line('c', 'd'), $line('d', 'e'), $line('e', 'f'), $line('f', 'c')]]);
check(strpos($dep, 'only main way to Alpha and Bravo') !== false && substr_count($dep, 'only main way to') === 1, 'the one place others depend on says whose only way it is');
check(strpos($draw(['places' => $places, 'lines' => [$line('a', 'b'), $line('b', 'c'), $line('c', 'd'), $line('d', 'e'), $line('e', 'f'), $line('f', 'a')]]), 'only main way to') === false, 'in a ring nobody is the only way');
// One place loses every line it has. The rest is judged by itself: Bravo joins Alpha and Charlie, Echo hangs on Delta.
$cutLines = [$line('f', 'a', ['state' => 'down']), $line('f', 'd', ['state' => 'down']), $line('a', 'b'), $line('b', 'c'), $line('a', 'c'), $line('c', 'd'), $line('a', 'd'), $line('d', 'e')];
$cutMap = $draw(['places' => $places, 'lines' => $cutLines]);
check(strpos($cutMap, 'only main way to Echo') !== false && substr_count($cutMap, 'only main way to') === 1, 'with one place cut off, the others still say whose only way they are');
check(preg_match('/data-place="f">(?:(?!<\/g><g data-place).)*>no main line works</', $cutMap) === 1 && substr_count($cutMap, '>no main line works<') === 1, 'and the place cut off says that no main line of its own works');
$halves = $draw(['places' => $places, 'lines' => [$line('a', 'b'), $line('b', 'c'), $line('c', 'd', ['state' => 'down']), $line('d', 'e'), $line('e', 'f')]]);
check(substr_count($halves, 'only main way to') === 2 && strpos($halves, 'no main line works') === false, 'a town in two halves is judged half by half, and neither half is cut off');
check(strpos($one($line('a', 'b')) . $one($line('a', 'b', ['road' => 'second', 'state' => 'down'])), 'no main line works') === false, 'a place that never had a main line is not said to have lost it');
$bm = $draw($both);
check(substr_count($bm, 'data-stands="home"') === 3 && substr_count($bm, 'data-stands="cloud"') === 3 && strpos($bm, '>home<') !== false && strpos($bm, '>cloud<') !== false, 'a home is drawn as a house and a cloud as a cloud, and the key names both');
check(strpos($rm . $out, 'data-stands') === false && strpos($rm . $out, '>home<') === false, 'and neither when the feed does not say');
$odd2 = $doc; $odd2['places'][0]['stands'] = 'tent';
check($draw($odd2) === $out, 'a word the map does not know is a plain building');
check($draw($doc) === $out, 'the same feed always gives the same map');
$plain = $draw(['columns' => [['key' => 'a']], 'rows' => [['a' => 'x']]]);
check(strpos($plain, '<svg') === false && strpos($plain, '<td>x</td>') !== false, 'any other feed is drawn as before');
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
