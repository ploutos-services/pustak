<?php
/**
 * 23-remove-context.php — remove a context the estate no longer declares, with its documents.
 *
 * Design: claude-shared design/ideas-context-removal-and-dev-address-skunkworks.md, section 2.2. The
 * counterpart of 11-add-context.py: an addition is declared in the estate file first and so is a removal — the
 * entry is deleted there, then this step removes what the ground still holds.
 *
 * Fed to the PHP that can bootstrap MODx ON STDIN, as create-documents.php is:
 *
 *     php -- <MODX_ROOT> <estate.json> [--dry-run] < setup/23-remove-context.php
 *     php -- <MODX_ROOT> <estate.json> <context key> [--dry-run] < setup/23-remove-context.php
 *
 * With no key it removes every context the estate file lists under `context_removals` (the counterpart of
 * `context_renames`), so a deploy's call is one constant line and the estate file decides. An estate that lists
 * none: "nothing to do", exit 0. With a key it removes that one context (the drill, tests/remove-context.sh).
 *
 * It works through MODx's own objects: each modResource of the context is removed with remove(), which carries
 * its template-variable values and group memberships; then the rows that name the context, then the modContext.
 *
 * It REFUSES, writing nothing (exit 1), when:
 *   - the estate file still declares the context;
 *   - the key is web or mgr;
 *   - a document of another context has its parent inside the context, or links to one of its ids ([[~id]]).
 * A context already absent is "already removed", exit 0, so a deploy may run this on every ground every time.
 *
 * AFTER the removal two things are checked, and a failure is exit 1 naming the table:
 *   - residue, DERIVED as 21-rename-context.py derives it: every `context_key` column the schema holds, and
 *     modx_access_context.target, must hold no row for the key;
 *   - every other context's document count equals its count before.
 * --dry-run prints every count and writes nothing.
 */
define('MODX_API_MODE', true);

$args = array_slice($argv, 1);
$dry = in_array('--dry-run', $args, true);
$args = array_values(array_filter($args, fn ($a) => $a !== '--dry-run'));
[$root, $estatePath, $only] = $args + ['', '', ''];
if (!$root || !is_file($root . '/index.php')) {
    fwrite(STDERR, "REFUSING: MODX_ROOT is " . var_export($root, true) . " and has no index.php\n");
    exit(2);
}
$estate = is_readable($estatePath) ? json_decode((string) file_get_contents($estatePath), true) : null;
if (!is_array($estate) || !is_array($estate['contexts'] ?? null)) {
    fwrite(STDERR, "REFUSING: the estate file " . var_export($estatePath, true) . " is not readable or has no contexts\n");
    exit(2);
}
$targets = $only !== '' ? [$only] : ($estate['context_removals'] ?? []);
if (!is_array($targets)) {
    fwrite(STDERR, "REFUSING: context_removals in the estate file is not a list\n");
    exit(2);
}
if (!$targets) {
    echo "this estate declares no context_removals: nothing to do\n";
    exit(0);
}
// Every refusal that needs no database is made for every target before MODx is touched.
foreach ($targets as $ctx) {
    if (!is_string($ctx) || !preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $ctx)) {
        fwrite(STDERR, "REFUSING: " . var_export($ctx, true) . " is not a context key\n");
        exit(2);
    }
    if (in_array($ctx, ['web', 'mgr'], true)) {
        fwrite(STDERR, "REFUSING: $ctx is MODx's own context. Nothing written.\n");
        exit(1);
    }
    if (array_key_exists($ctx, $estate['contexts'])) {
        fwrite(STDERR, "REFUSING: the estate still declares the context $ctx. Delete its entry from the estate file first. Nothing written.\n");
        exit(1);
    }
}

require_once $root . '/index.php';
$modx->initialize('mgr');
$modx->user = $modx->getObject(MODX\Revolution\modUser::class, ['sudo' => 1]);

use MODX\Revolution\modContext;
use MODX\Revolution\modResource;

$p = $modx->getOption('table_prefix');
$one = function (string $sql, array $bind = []) use ($modx) {
    $st = $modx->prepare($sql);
    $st->execute($bind);
    return $st->fetchColumn();
};
$all = function (string $sql, array $bind = []) use ($modx) {
    $st = $modx->prepare($sql);
    $st->execute($bind);
    return $st->fetchAll(PDO::FETCH_NUM);
};

$removeContext = function (string $ctx, bool $dry) use ($modx, $p, $one, $all): int {
    $context = $modx->getObject(modContext::class, ['key' => $ctx]);
    $docs = (int) $one("SELECT COUNT(*) FROM {$p}site_content WHERE context_key = ?", [$ctx]);
    if (!$context && $docs === 0) {
        echo "already removed: no context $ctx on this ground\n";
        return 0;
    }

    // Every column that holds a context key, derived from the schema; the access table says it as `target`.
    $columns = $all("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = DATABASE() "
        . "AND column_name = 'context_key' ORDER BY table_name");
    $columns[] = ["{$p}access_context", 'target'];
    $columns[] = ["{$p}context", 'key'];
    $holding = function () use ($columns, $one, $ctx) {
        $out = [];
        foreach ($columns as [$t, $c]) {
            $n = (int) $one("SELECT COUNT(*) FROM `$t` WHERE `$c` = ?", [$ctx]);
            if ($n) {
                $out["$t.$c"] = $n;
            }
        }
        return $out;
    };
    $others = function () use ($all, $p, $ctx) {
        $out = [];
        foreach ($all("SELECT context_key, COUNT(*) FROM {$p}site_content WHERE context_key <> ? GROUP BY context_key ORDER BY context_key", [$ctx]) as [$k, $n]) {
            $out[$k] = (int) $n;
        }
        return $out;
    };

    // What outside the context leans on it: a child, or a link to one of its ids.
    $ids = array_map(fn ($r) => (int) $r[0], $all("SELECT id FROM {$p}site_content WHERE context_key = ?", [$ctx]));
    $leaning = [];
    if ($ids) {
        $in = implode(',', $ids);
        foreach ($all("SELECT id, context_key, alias, parent FROM {$p}site_content WHERE context_key <> ? AND parent IN ($in)", [$ctx]) as [$id, $k, $a, $par]) {
            $leaning[] = "$k/$a (id $id) has its parent $par inside $ctx";
        }
        $link = '\\[\\[~(' . implode('|', $ids) . ')[^0-9]';
        foreach ($all("SELECT id, context_key, alias FROM {$p}site_content WHERE context_key <> ? AND content REGEXP ?", [$ctx, $link]) as [$id, $k, $a]) {
            $leaning[] = "$k/$a (id $id) links to a page of $ctx";
        }
    }
    if ($leaning) {
        fwrite(STDERR, "REFUSING: pages outside $ctx lean on it. Nothing written.\n  " . implode("\n  ", $leaning) . "\n");
        return 1;
    }

    $before = $others();
    echo "context $ctx: $docs document(s)\n";
    foreach ($holding() as $where => $n) {
        echo "  holds the key: $where = $n\n";
    }
    if ($dry) {
        echo "dry run: nothing written\n";
        return 0;
    }

    // The documents, through MODx: a parent's remove() carries its children, so the roots are enough and the loop
    // ends when none is left.
    $removed = 0;
    while ($doc = $modx->getObject(modResource::class, ['context_key' => $ctx])) {
        $id = $doc->get('id');
        if (!$doc->remove()) {
            fwrite(STDERR, "FAILED: MODx would not remove document $id of $ctx\n");
            return 1;
        }
        $removed++;
    }
    // The rows that name the context without being its documents, each through its own class where MODx maps one.
    $tableClass = [];
    foreach ([
        MODX\Revolution\modAccessContext::class, MODX\Revolution\modContextSetting::class, MODX\Revolution\modContextResource::class,
        MODX\Revolution\modAccessResourceGroup::class, MODX\Revolution\modAccessResource::class, MODX\Revolution\modAccessCategory::class,
        MODX\Revolution\modAccessElement::class, MODX\Revolution\modAccessTemplateVar::class, MODX\Revolution\modAccessNamespace::class,
        MODX\Revolution\Sources\modAccessMediaSource::class, MODX\Revolution\Sources\modMediaSourceContext::class,
        MODX\Revolution\Sources\modMediaSourceElement::class,
    ] as $class) {
        $t = $modx->getTableName($class);
        if ($t) {
            $parts = explode('.', str_replace('`', '', $t));
            $tableClass[end($parts)] = $class;
        }
    }
    foreach ($columns as [$t, $c]) {
        if ($t === "{$p}context" || $t === "{$p}site_content") {
            continue;
        }
        $class = $tableClass[$t] ?? null;
        if (!$class) {
            continue;
        }
        foreach ($modx->getCollection($class, [$c => $ctx]) as $row) {
            $row->remove();
        }
    }
    if ($context && !$context->remove()) {
        fwrite(STDERR, "FAILED: MODx would not remove the context $ctx\n");
        return 1;
    }
    $modx->cacheManager->refresh();

    $left = $holding();
    if ($left) {
        fwrite(STDERR, "FAILED: rows still hold the key $ctx after the removal:\n");
        foreach ($left as $where => $n) {
            fwrite(STDERR, "  $where = $n\n");
        }
        return 1;
    }
    $after = $others();
    if ($after !== $before) {
        fwrite(STDERR, "FAILED: another context's document count changed.\n  before " . json_encode($before) . "\n  after  " . json_encode($after) . "\n");
        return 1;
    }
    echo "removed context $ctx: $docs document(s) ($removed removed at the root, their children with them); no row holds the key; "
        . count($after) . " other context(s) unchanged\n";
    return 0;
};

$rc = 0;
foreach ($targets as $ctx) {
    $rc = max($rc, $removeContext($ctx, $dry));
}
$modx->cacheManager->refresh();
exit($rc);
