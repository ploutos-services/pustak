<?php
declare(strict_types=1);
/**
 * outside-text-is-text — text from a feed or a search's answer never leaves a snippet as a live MODx tag.
 *
 * MODx parses what a snippet returns, so `[[++a.secret]]` in a feed's cell would print that setting to the reader.
 * A marked tag is put in EVERY string of each document shape the renderers know, keys excepted, and the output must
 * hold no `[[` and must still show the words. The page's own block (&from) keeps its page links, resolved.
 *
 *   php tests/outside-text-is-text.php
 *   php tests/outside-text-is-text.php red    seen red: the brackets are left as they came
 */
$pass = 0; $fail = 0;
function check(bool $ok, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($detail !== '') echo '        ' . substr($detail, 0, 600) . "\n"; }
}
const TAG = '[[++a.secret]]';

class StubResource {
    public $content = '';
    public function get($k) { return $k === 'content' ? $this->content : ($k === 'id' ? 7 : 'Feeds'); }
}
class StubModx {
    public $resource; public $user = null; public $context = null; public $settings = [];
    public function __construct() { $this->resource = new StubResource(); }
    public function getOption($key, $props = null, $default = null) {
        return is_array($props) && isset($props[$key]) ? $props[$key] : ($this->settings[$key] ?? $default);
    }
    public function log($level, $msg) { }
    public function makeUrl($id, $c = '', $a = '', $s = -1) { return "page-$id.html"; }
    public function getPlaceholder($k) { return null; }
    public function setPlaceholder($k, $v) { }
    public function runSnippet($name, $scriptProperties = []) {
        $modx = $this;
        $code = (string) file_get_contents(dirname(__DIR__) . "/common/snippets/$name.php");
        if (($GLOBALS['argv'][1] ?? '') === 'red') {
            $code = str_replace("['[' => '&#91;', ']' => '&#93;']", "['[' => '[']", $code);
        }
        extract($scriptProperties);
        return (string) eval($code);
    }
}
$draw = function (array $props, string $content = ''): string {
    $m = new StubModx(); $m->resource->content = $content;
    return $m->runSnippet('tableRenderer', $props);
};
// The tag at the end of every string value; `type`, `key` and the other words the renderer reads as names stay whole.
$names = ['key', 'type', 'item', 'href', 'by', 'mark', 'format', 'icon', 'from', 'to', 'state', 'stands', 'road', 'dials', 'colour'];
$poison = function ($v, $k = '') use (&$poison, $names) {
    if (is_array($v)) { $o = []; foreach ($v as $kk => $x) { $o[$kk] = $poison($x, $kk); } return $o; }
    return is_string($v) && !in_array($k, $names, true) ? $v . TAG : $v;
};
$inert = function (string $out, string $label, bool $shows = true): void {
    check(strpos($out, '[[') === false, "$label: no live tag", $out);
    if ($shows) { check(strpos($out, '&#91;&#91;++a.secret&#93;&#93;') !== false, "$label: the words are still shown", $out); }
};

$table = ['title' => 'T', 'generated' => '2026-01-01T00:00:00Z',
    'columns' => [
        ['key' => 'a', 'label' => 'A'], ['key' => 't', 'label' => 'When', 'type' => 'time'], ['key' => 's', 'label' => 'S', 'type' => 'status'],
        ['key' => 'l', 'label' => 'L', 'type' => 'list', 'item' => '{x}: {y}'], ['key' => 'u', 'label' => 'U', 'type' => 'link', 'href' => 'url'],
        ['key' => 'g', 'label' => 'G', 'type' => 'gitea', 'href' => 'url'], ['key' => 'f', 'label' => 'F', 'type' => 'feed', 'href' => 'url'],
        ['key' => 'm', 'label' => 'M', 'type' => 'atom'], ['key' => 'h', 'label' => 'H', 'type' => 'heat'], ['key' => 'p', 'label' => 'P', 'span' => true],
        ['key' => 'q', 'label' => 'Q', 'mark' => 's', 'tip' => ['a', ['key' => 'p', 'label' => 'P']]],
        ['key' => 'acts', 'label' => 'Do', 'type' => 'actions', 'items' => [['key' => 'u', 'type' => 'link', 'href' => 'url']]]],
    'legend' => [['status' => 'ok', 'label' => 'fine', 'colour' => 'success']],
    'marks' => [['value' => 'ok', 'label' => 'good', 'colour' => 'info']], 'notes' => ['a note'], 'totals' => ['a' => 'sum'],
    'groups' => [['heading' => 'G1', 'rows' => [
        ['a' => 'one', 't' => '2026-01-01', 's' => 'ok', 'l' => [['x' => 'k', 'y' => 'v']], 'u' => 'word', 'url' => 'https://example.org/x', 'g' => 'doc', 'f' => 'feed', 'm' => 'atom', 'h' => 'ok', 'p' => 'same', 'q' => 'qq'],
        ['a' => 'two', 'p' => 'same']]]]];
foreach ([[], ['feedBase' => 'https://site.example/feeds'], ['noTitle' => 1]] as $i => $more) {
    $inert($draw(['json' => json_encode($poison($table))] + $more), "a self-describing document, call $i");
}
$inert($draw(['json' => json_encode($poison(['tables' => [$table, $table], 'legend' => $table['legend'], 'marks' => $table['marks']]))]), 'several tables in one document');

$rows = ['meta' => 'M', 'jobs' => [['n' => 'job', 'w' => 'https://example.org/', 's' => 'ok', 'when' => '2026-01-01', 'sec' => 'one']]];
$inert($draw(['json' => json_encode($poison($rows)), 'rows' => 'jobs', 'columns' => 'n=Name,s=State,when=When', 'link' => 'n:w', 'badge' => 's', 'localTime' => 'when',
              'group' => 'sec', 'tip' => 's:n=Name', 'caption' => 'At {meta}']), 'a plain document with every page property');
$inert($draw(['json' => json_encode([[TAG => 'x']])]), 'a column named by the data');
$inert($draw(['json' => '{"a":1}', 'rows' => TAG]), 'an error that repeats what it was given', false);

$inert($draw(['json' => json_encode($poison(['title' => 'Net', 'places' => [['key' => 'a', 'label' => 'Alpha', 'addresses' => [['ip' => '192.0.2.1', 'fixed' => true]]], ['key' => 'b', 'label' => 'Bravo']],
    'lines' => [['from' => 'a', 'to' => 'b', 'kind' => 'WireGuard', 'state' => 'up'], ['from' => 'a', 'to' => TAG, 'kind' => 'x']]]))]), 'a map');

// feedView and folderSearch escape through one $h, taken from the file and run on the tag.
foreach (['feedView', 'folderSearch', 'networkMap'] as $s) {
    $code = (string) file_get_contents(dirname(__DIR__) . "/common/snippets/$s.php");
    check(preg_match('/^\$h\s*= (function .*);$/m', $code, $m) === 1, "$s has one escaper");
    $h = eval('return ' . (($GLOBALS['argv'][1] ?? '') === 'red' ? str_replace("['[' => '&#91;', ']' => '&#93;']", "['[' => '[']", $m[1]) : $m[1]) . ';');
    check($h('<b>' . TAG) === '&lt;b&gt;&#91;&#91;++a.secret&#93;&#93;', "$s's escaper leaves no live tag", $h(TAG));
}

echo "links\n";
$page = function (string $href) use ($draw): string {
    return $draw(['from' => 'd', 'columns' => 'n=Name', 'link' => 'n:u'],
        '<script type="application/ld+json" id="d">' . json_encode([['n' => 'Form', 'u' => $href]], JSON_UNESCAPED_SLASHES) . '</script>');
};
$feed = function (string $href) use ($draw): string {
    return $draw(['json' => json_encode([['n' => 'Form', 'u' => $href]]), 'columns' => 'n=Name', 'link' => 'n:u']);
};
check(strpos($page('[[~502]]'), '<a href="page-502.html">Form</a>') !== false, "a page link in the page's own block opens the page", $page('[[~502]]'));
foreach (['#addison', '/#dbgroup', '?q=1#top'] as $place) {
    check(strpos($page("[[~502]]$place"), '<a href="page-502.html' . $place . '">Form</a>') !== false, "a link to $place on a page opens there", $page("[[~502]]$place"));
}
check(strpos($page('[[~502]]#[[++a.secret]]'), '[[') === false, 'a tag behind a page link does not run');
check(strpos($page('[[~]]#here'), '<a') === false, 'a place on no page is plain text');
check(strpos($page('[[~]]'), '<a') === false && strpos($page('[[~]]'), 'Form') !== false, 'a page link to nothing is plain text');
check(strpos($page('[[++a.secret]]'), '[[') === false, 'any other tag there does not run');
foreach (['https://example.org/', '/here', 'mailto:a@example.org', 'tel:+1555'] as $ok) {
    check(strpos($feed($ok), '<a href="' . $ok . '">') !== false, "from a feed, $ok is a link", $feed($ok));
}
foreach (['javascript:alert(1)', 'data:text/html,x', " java\nscript:alert(1)", '[[~502]]x:y'] as $bad) {
    check(strpos($feed($bad), '<a') === false, 'from a feed, ' . json_encode($bad) . ' is plain text', $feed($bad));
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
