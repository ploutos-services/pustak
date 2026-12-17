<?php
/**
 * elements-report-tables — the actuator's `?report=elements` reads tables and columns MODX really has.
 *
 * The report runs one SELECT per element kind and skips a query that fails, so a wrong table or column
 * name makes a kind vanish from the report without a word: chunks were read from `site_chunks` and
 * templates by `name`, and the report listed no chunk and no template at all. This suite reads the list
 * from common/snippets/actuatorInfo.php and holds every row to MODX's own schema
 * (<MODX_ROOT>/core/src/Revolution/mysql/mod<Kind>.php): its table, and both of its columns.
 *
 *   php tests/elements-report-tables.php <docroot>     (or MODX_ROOT=<docroot>; run-all passes it as argv,
 *                                                       because docker exec carries no environment)
 */
declare(strict_types=1);

$root = ($argv[1] ?? '') ?: (getenv('MODX_ROOT') ?: '');
$schemaDir = rtrim($root, '/') . '/core/src/Revolution/mysql';
if ($root === '' || !is_dir($schemaDir)) {
    fwrite(STDERR, "REFUSING TO RUN: MODX_ROOT names no MODX install with core/src/Revolution/mysql — set it to the bench docroot.\n");
    exit(2);
}
$pass = 0; $fail = 0;
function check(bool $ok, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($ok) { $pass++; echo "  ok    $label\n"; }
    else { $fail++; echo "  FAIL  $label\n"; if ($detail !== '') echo "        $detail\n"; }
}

/** MODX's declared table and field names for one class, with the fields its parent classes declare
 *  (a plugin's and a snippet's `name` is modScript's, and modScript's parent is modElement). */
function schema(string $dir, string $class): array {
    $table = null; $fields = [];
    for ($c = $class, $hops = 0; $c !== null && $hops < 6; $hops++) {
        $src = (string) @file_get_contents("$dir/$c.php");
        if ($table === null && preg_match("#'table' => '([a-z_]+)'#", $src, $t)) { $table = $t[1]; }
        if (preg_match("#'fields' =>\s*array\s*\((.*?)\),#s", $src, $f) || preg_match("#'fields' =>\s*\[(.*?)\],#s", $src, $f)) {
            preg_match_all("#'([a-z_]+)' =>#", $f[1], $k);
            $fields = array_merge($fields, $k[1]);
        }
        $cls = (string) @file_get_contents(dirname($dir) . "/$c.php");
        $c = preg_match('#class\s+' . $c . '\s+extends\s+\S*?(mod[A-Za-z]+)\b#', $cls, $e) ? $e[1] : null;
    }
    return [$table, array_values(array_unique($fields))];
}

$src = (string) file_get_contents(dirname(__DIR__) . '/common/snippets/actuatorInfo.php');
preg_match_all("#\['(site_[a-z_]+)',\s*'([a-z_]+)',\s*'([a-z_]+)',\s*'(plugin|snippet|chunk|template)'\]#", $src, $rows, PREG_SET_ORDER);
$classOf = ['plugin' => 'modPlugin', 'snippet' => 'modSnippet', 'chunk' => 'modChunk', 'template' => 'modTemplate'];

echo "control — the schema reader knows MODX's plugin table\n";
[$pt, $pf] = schema($schemaDir, 'modPlugin');
check($pt === 'site_plugins' && in_array('plugincode', $pf, true), 'modPlugin is site_plugins with a plugincode field',
      'got: ' . var_export($pt, true) . ' ' . implode(',', $pf));
if ($pt !== 'site_plugins') { echo "\nREFUSING TO CONTINUE: the control failed.\n"; exit(2); }

echo "\nthe report's rows, against the schema\n";
check(count($rows) === 4 && array_column($rows, 4) === ['plugin', 'snippet', 'chunk', 'template'],
      'actuatorInfo lists the four kinds, each as [table, name column, body column, kind]',
      'found: ' . json_encode(array_column($rows, 0)));
foreach ($rows as [, $table, $nameCol, $bodyCol, $kind]) {
    [$t, $fields] = schema($schemaDir, $classOf[$kind]);
    check($t === $table, "$kind: table $table is MODX's", "MODX's table for {$classOf[$kind]}: " . var_export($t, true));
    check(in_array($nameCol, $fields, true), "$kind: name column $nameCol exists", 'fields: ' . implode(',', $fields));
    check(in_array($bodyCol, $fields, true), "$kind: body column $bodyCol exists", 'fields: ' . implode(',', $fields));
}

echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
