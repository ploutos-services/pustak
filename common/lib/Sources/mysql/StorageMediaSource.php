<?php
namespace Pustak\Modx\Sources\mysql;

/** xPDO's platform class for Pustak\Modx\Sources\StorageMediaSource: a row of modx_media_sources, no fields of its own. */
class StorageMediaSource extends \Pustak\Modx\Sources\StorageMediaSource
{
    public static $metaMap = [
        'package' => 'Pustak\\Modx\\Sources',
        'version' => '3.0',
        'extends' => 'MODX\\Revolution\\Sources\\modMediaSource',
        'tableMeta' => ['engine' => 'InnoDB'],
        'fields' => [],
        'fieldMeta' => [],
    ];
}
