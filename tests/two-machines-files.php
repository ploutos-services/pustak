<?php
/**
 * two-machines-files.php — the Protected library (StorageMediaSource) driven through ONE docroot, for
 * tests/two-machines.sh. Each act goes through the same MODx call the manager makes.
 *
 *   php tests/two-machines-files.php <docroot> upload <file>          the manager's upload (uploadObjectsToContainer)
 *   php tests/two-machines-files.php <docroot> list                   the names the manager's file list shows
 *   php tests/two-machines-files.php <docroot> read <name>            the bytes, to stdout
 *   php tests/two-machines-files.php <docroot> link <context> <name>  a new Static Resource with content storage:<name>,
 *                                                                     saved as the manager saves it (OnDocFormSave); prints "<id> <content>"
 *   php tests/two-machines-files.php <docroot> unlink <id>            removes that resource
 *   php tests/two-machines-files.php <docroot> delete <name>          the manager's delete; prints "deleted" or "refused"
 */
[$self, $root, $act] = array_pad($argv, 3, '');
if (!is_file("$root/index.php")) {
    fwrite(STDERR, "REFUSING: no MODx index.php under '$root'\n");
    exit(2);
}
define('MODX_API_MODE', true);
require "$root/index.php";
$modx->initialize('mgr');
$sid = (int) $modx->getOption('storage.protected_source');
$src = $modx->getObject(\MODX\Revolution\Sources\modMediaSource::class, $sid);
if (!$src || !$src->initialize()) {
    fwrite(STDERR, "the Protected source ($sid) did not initialise\n");
    exit(1);
}
switch ($act) {
    case 'upload':
        $tmp = tempnam(sys_get_temp_dir(), 'two-machines-');   // the upload's tmp_name, as PHP leaves it
        copy($argv[3], $tmp);
        $ok = $src->uploadObjectsToContainer('/', [['name' => basename($argv[3]), 'tmp_name' => $tmp,
            'error' => 0, 'size' => filesize($tmp), 'type' => 'text/plain']]);
        @unlink($tmp);
        echo $ok ? "uploaded\n" : 'refused: ' . json_encode($src->getErrors()) . "\n";
        exit($ok ? 0 : 1);
    case 'list':
        foreach ($src->getObjectsInContainer('/') as $o) {
            echo $o['name'] ?? $o['text'] ?? '', "\n";
        }
        exit(0);
    case 'read':
        echo $src->getFilesystem()->read($argv[3]);
        exit(0);
    case 'link':
        $r = $modx->newObject(\MODX\Revolution\modStaticResource::class);
        $r->fromArray(['pagetitle' => 'two-machines ' . $argv[4], 'alias' => 'two-machines-' . bin2hex(random_bytes(4)),
            'context_key' => $argv[3], 'content' => 'storage:' . $argv[4], 'published' => 0, 'hidemenu' => 1]);
        $r->save();
        $modx->invokeEvent('OnDocFormSave', ['mode' => 'new', 'id' => $r->get('id'), 'resource' => &$r]);
        $fresh = $modx->getObject(\MODX\Revolution\modResource::class, $r->get('id'));
        echo $r->get('id'), ' ', $fresh->get('content'), "\n";
        exit(0);
    case 'unlink':
        $r = $modx->getObject(\MODX\Revolution\modResource::class, (int) $argv[3]);
        exit($r && $r->remove() ? 0 : 1);
    case 'delete':
        echo $src->removeObject($argv[3]) ? "deleted\n" : "refused\n";
        exit(0);
}
fwrite(STDERR, "unknown act '$act'\n");
exit(2);
