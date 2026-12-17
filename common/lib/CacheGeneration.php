<?php
/**
 * CacheGeneration — every machine serving one MODx database keeps its own cache, and follows a
 * generation kept in that database (claude-shared design/modx-many-machines-skunkworks.md, part 1).
 *
 * WHY. MODx caches settings, contexts, elements and pages as PHP files under core/cache, on the
 * machine that built them (its cache path, core/cache by default). A save or a deploy refreshes the cache of the machine it ran on and no
 * other, so a second machine would go on serving what it had. The cache stays local: it is derived
 * data, and local is where it is fastest and where its loss costs nothing. What is shared is the fact
 * that it is stale, in the one source of truth, the database.
 *
 * HOW, BY TWO MODX EVENTS (the cacheGeneration plugin calls this class):
 *   OnCacheUpdate — fired at the end of every modCacheManager::refresh(): the manager's "clear cache",
 *     a resource save, clear-cache.php, a deploy's refresh. A new random generation is written to the
 *     system setting `pustak.cache_generation`, and recorded as this machine's own.
 *   OnMODXInit — fired on every request once the config and context are loaded. The setting is read
 *     from the database, never from the cache. If it differs from this machine's own, the cache is
 *     refreshed and the config and context reloaded, so the request that notices is served new.
 *
 * A RANDOM VALUE, NOT A COUNTER: a restore brings another ground's value, which differs from every
 * machine's own, so each refreshes; a counter could come back equal.
 * NO ECHO: the refresh a machine makes because it followed writes no new generation, or two machines
 * would bump each other for ever.
 * NEVER BLOCKS: the lock is non-blocking. While one request refreshes, another is served from the
 * cache it already has, and the next request sees the new one.
 * NEVER BREAKS A PAGE: any failure here is logged and the request goes on with the cache it has.
 */

namespace Pustak\Modx;

use MODX\Revolution\modSystemSetting;
use MODX\Revolution\modX;

final class CacheGeneration
{
    public const SETTING = 'pustak.cache_generation';

    /** True while this request refreshes because it followed: that refresh writes no generation. */
    private static bool $following = false;

    /** The generation in the database, read past every cache; '' when there is none yet. */
    public static function shared(modX $modx): string
    {
        $stmt = $modx->prepare('SELECT `value` FROM ' . $modx->getTableName(modSystemSetting::class)
                             . ' WHERE `key` = ?');
        if (!$stmt || !$stmt->execute([self::SETTING])) {
            throw new \RuntimeException('could not read ' . self::SETTING);
        }
        $v = $stmt->fetchColumn();
        return $v === false ? '' : (string) $v;
    }

    /** This machine's file: the generation its cache was built at. */
    public static function ownPath(modX $modx): string
    {
        return rtrim((string) $modx->getCachePath(), '/') . '/pustak/generation';
    }

    public static function own(modX $modx): string
    {
        $v = @file_get_contents(self::ownPath($modx));
        return $v === false ? '' : trim($v);
    }

    private static function setOwn(modX $modx, string $gen): void
    {
        $p = self::ownPath($modx);
        if (!is_dir(dirname($p))) {
            @mkdir(dirname($p), 0775, true);
        }
        $tmp = $p . '.' . getmypid();
        if (@file_put_contents($tmp, $gen . "\n") === false || !@rename($tmp, $p)) {
            @unlink($tmp);
            throw new \RuntimeException("could not write $p");
        }
    }

    /** OnCacheUpdate: a refresh happened here. Tell every machine, unless this refresh was following. */
    public static function onCacheUpdate(modX $modx): void
    {
        if (self::$following) {
            return;
        }
        try {
            $gen = bin2hex(random_bytes(16));
            $stmt = $modx->prepare('INSERT INTO ' . $modx->getTableName(modSystemSetting::class)
                . ' (`key`, `value`, `xtype`, `namespace`, `area`, `editedon`) VALUES (?, ?, \'textfield\', \'core\', \'caching\', NOW())'
                . ' ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `editedon` = NOW()');
            if (!$stmt || !$stmt->execute([self::SETTING, $gen])) {
                throw new \RuntimeException('could not write ' . self::SETTING);
            }
            self::setOwn($modx, $gen);
        } catch (\Throwable $e) {
            $modx->log(modX::LOG_LEVEL_ERROR, 'cacheGeneration: the refresh here was NOT announced to the other machines: '
                . $e->getMessage());
        }
    }

    /** OnMODXInit: if the database's generation moved, rebuild this machine's cache and follow it. */
    public static function onInit(modX $modx): void
    {
        try {
            $shared = self::shared($modx);
            if ($shared === '' || $shared === self::own($modx)) {
                return;
            }
            $lockPath = self::ownPath($modx) . '.lock';
            if (!is_dir(dirname($lockPath))) {
                @mkdir(dirname($lockPath), 0775, true);
            }
            $lock = @fopen($lockPath, 'c');
            if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
                return;   // another request is refreshing; this one is served from the cache it has
            }
            try {
                $shared = self::shared($modx);       // read again under the lock
                if ($shared === self::own($modx)) {
                    return;
                }
                self::$following = true;
                try {
                    self::refresh($modx);
                } finally {
                    self::$following = false;
                }
                self::setOwn($modx, $shared);
                if ($modx->context) {
                    $modx->reloadContext();
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        } catch (\Throwable $e) {
            $modx->log(modX::LOG_LEVEL_ERROR, 'cacheGeneration: could not follow the shared generation: ' . $e->getMessage());
        }
    }

    /** A full refresh and a config reload, the error log carried around it as clear-cache.php does. */
    private static function refresh(modX $modx): void
    {
        $cache = rtrim((string) $modx->getCachePath(), '/');
        $logs = $cache . '/logs';
        $keep = dirname($cache) . '/cache-logs-keep-' . getmypid();
        $moved = is_dir($logs) && @rename($logs, $keep);
        try {
            $modx->reloadConfig();   // refresh() and then the config read again from the new cache
        } finally {
            if ($moved && !@rename($keep, $logs)) {
                $modx->log(modX::LOG_LEVEL_ERROR, "cacheGeneration: core/cache/logs is at $keep and could not be put back");
            }
        }
    }
}
