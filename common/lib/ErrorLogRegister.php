<?php
/**
 * ErrorLogRegister — MODX's log as a stream: every line it logs goes to PHP's error_log(), never to a
 * file in the docroot (twelve-factor's eleventh factor: logs are a stream).
 *
 * WHY. MODX's own targets are ECHO, HTML, FILE and ARRAY (xPDO::_log). FILE wrote
 * <MODX_ROOT>/core/logs/error.log, a file on the docroot that a ground must be entered to read and
 * that a move leaves behind. PHP's error_log() is the ground's stream: the php:8.4-fpm container
 * sends it to the container's standard error, so the journal; php-fpm on a bench sends it to the
 * pool's error log; the PHP command line sends it to standard error. Where it lands is the ground's,
 * not the application's.
 *
 * HOW, BY MODX'S DOCUMENTED EXTENSION POINT. modX::setLogTarget() takes a modRegister, and
 * modX::_log() hands every message at or under the log level to the register's send() — FATAL too,
 * before MODX stops (modX.php _log/_logInRegister). modRegister is abstract, documented as "implement a
 * derivative of this class"; this is that derivative. It reads nothing back: a stream is written,
 * never read, so read() answers nothing and the rest are no-ops.
 *
 * WHO SETS IT. The errorLogStream plugin, on OnContextInit, when the system setting
 * `estate_log_target` is `error_log` (setup/02-system-settings.py writes it on every ground). MODX
 * re-reads its own `log_target` at every context initialisation and then fires OnContextInit, so the
 * plugin replaces the target each time. MODX's own `log_target` is left FILE on purpose: MODX reads
 * a value it does not know as ECHO, which is the page body, so a ground where the plugin did not run
 * (not deployed, disabled, a message logged before contexts load) falls back to the file and never
 * prints a log line into a page.
 */

namespace Pustak\Modx;

use MODX\Revolution\Registry\modRegister;

final class ErrorLogRegister extends modRegister
{
    /** The system setting, and its value, that ask for this register. */
    public const SETTING = 'estate_log_target';
    public const STREAM = 'error_log';

    /** One line per message, the shape MODX's FILE target writes, prefixed so a stream reader can find it. */
    public static function line(array $m): string
    {
        $where = (($m['def'] ?? '') !== '' ? ' in ' . $m['def'] : '')
               . (($m['file'] ?? '') !== '' ? ' @ ' . $m['file'] : '')
               . (($m['line'] ?? '') !== '' ? ' : ' . $m['line'] : '');
        $msg = str_replace(["\r", "\n"], ['', ' | '], (string) ($m['msg'] ?? ''));
        return 'MODX [' . ($m['level'] ?? '?') . ']' . ($where !== '' ? ' (' . trim($where) . ')' : '') . ' ' . $msg;
    }

    public function send($topic, $message, array $options = [])
    {
        // The request's ID, and who served it, in front of the line (Trace.php; absent for the moment a deploy copies it).
        $before = '';
        if (is_file(__DIR__ . '/Trace.php')) {
            require_once __DIR__ . '/Trace.php';
            $before = Trace::prefix();
        }
        foreach ((array) $message as $m) {
            if (is_array($m)) {
                error_log($before . self::line($m));
            }
        }
        return true;
    }

    public function read(array $options = []) { return []; }
    public function connect(array $attributes = []) { return true; }
    public function close() { return true; }
    public function clear($topic) { return true; }

    /** Attach to this MODX when the setting asks for it. Returns true when MODX now logs to the stream. */
    public static function attach($modx): bool
    {
        if ((string) $modx->getOption(self::SETTING) !== self::STREAM) {
            return false;
        }
        $modx->setLogTarget(new self($modx, 'error_log'));
        return true;
    }
}
