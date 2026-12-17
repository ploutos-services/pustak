<?php
/**
 * StorageMediaSource — a MODx media source whose files live in the Storage service, not on the machine
 * (claude-shared design/modx-many-machines-skunkworks.md, part 2). StorageAdapter carries the whole of
 * the file behaviour; this class gives it to MODx's media library and names it.
 *
 * A file picked from this source is written into a Static Resource as `storage:<name>` (the source's
 * `baseUrl` is `storage:`); storeProtectedFile turns that into the file's bare sha1 on save, which
 * deliverStorageFile serves behind the page's access rules.
 * Registered with xPDO by the storageSource plugin, on OnMODXInit.
 */

namespace Pustak\Modx\Sources;

use MODX\Revolution\modStaticResource;
use MODX\Revolution\Sources\modMediaSource;
use Pustak\Modx\StorageAdapter;
use Pustak\Modx\StorageDoor;
use xPDO\xPDO;

require_once dirname(__DIR__) . '/StorageAdapter.php';

class StorageMediaSource extends modMediaSource
{
    /** The `meta.source` this library's uploads carry in Storage. */
    public const LIBRARY = 'protected';

    public ?StorageAdapter $storage = null;

    /** Storage files have no visibility of their own: the resource that serves one decides who may read it. */
    protected $visibility_files = false;
    protected $visibility_dirs = false;

    public function initialize()
    {
        parent::initialize();
        try {
            $door = new StorageDoor((string) $this->xpdo->getOption('storage.base_url'));
            $xpdo = $this->xpdo;
            $this->storage = new StorageAdapter($door, self::LIBRARY, static function (string $sha1) use ($xpdo): bool {
                return $xpdo->getCount(modStaticResource::class, ['content' => $sha1]) > 0;
            });
            $this->loadFlySystem($this->storage);
        } catch (\Throwable $e) {
            $this->xpdo->log(xPDO::LOG_LEVEL_ERROR, $this->xpdo->lexicon('source_err_init', ['source' => $this->get('name')])
                . ' ' . $e->getMessage());
            return false;
        }
        return true;
    }

    public function getTypeName()
    {
        return 'Storage';
    }

    public function getTypeDescription()
    {
        return 'Files kept in the Storage service, the same from every machine; none on this one.';
    }

    public function getDefaultProperties()
    {
        return [
            'basePath'         => ['name' => 'basePath', 'type' => 'textfield', 'value' => ''],
            'basePathRelative' => ['name' => 'basePathRelative', 'type' => 'combo-boolean', 'value' => false],
            'baseUrl'          => ['name' => 'baseUrl', 'type' => 'textfield', 'value' => 'storage:'],
            'baseUrlRelative'  => ['name' => 'baseUrlRelative', 'type' => 'combo-boolean', 'value' => false],
        ];
    }
}
