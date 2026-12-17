<?php
/**
 * two-machines-save.php — a resource save made THROUGH one docroot, for tests/two-machines.sh: the content
 * is written and then the cache refresh the manager's save makes (Processors/Resource/Update::clearCache,
 * MODx 3) runs in that docroot.
 *
 *     php tests/two-machines-save.php <docroot> <resource id> <content file>
 *     php tests/two-machines-save.php <docroot> refresh            (a full refresh, as clear-cache.php)
 */
[$self, $root, $what] = array_pad($argv, 3, '');
if (!is_file("$root/index.php")) {
    fwrite(STDERR, "REFUSING: no MODx index.php under '$root'\n");
    exit(2);
}
define('MODX_API_MODE', true);
require "$root/index.php";
$modx->initialize('mgr');

if ($what === 'refresh') {
    $modx->cacheManager->refresh();
    echo "refreshed\n";
    exit(0);
}
$file = $argv[3] ?? '';
$r = $modx->getObject(\MODX\Revolution\modResource::class, (int) $what);
if (!$r || !is_file($file)) {
    fwrite(STDERR, "REFUSING: no resource $what, or no content file '$file'\n");
    exit(2);
}
$r->set('content', file_get_contents($file));
if (!$r->save()) {
    fwrite(STDERR, "the save of resource $what failed\n");
    exit(1);
}
$ctx = [$r->get('context_key')];
$modx->cacheManager->refresh([
    'db' => [],
    'auto_publish' => ['contexts' => $ctx],
    'context_settings' => ['contexts' => $ctx],
    'resource' => ['contexts' => $ctx],
]);
echo "saved $what\n";
