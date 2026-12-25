<?php
/**
 * SecurityLine — one line in the log each time the manager shows, changes or refuses a person's record.
 *
 *   security who=<username> act=<open|change> tenant=- kind=person id=<numbers|list> whose=<the same> answer=<given|refused> status=<code>
 *
 * After a breach the question is whose record was seen, by whom and when. The line names people by number and holds no
 * detail of theirs; `who` is the account that asked. Trace's prefix stands in front, so the line is found by its request.
 *
 * WHAT IT WATCHES. The manager's user pages (security/user, security/user/update) and every processor under
 * Security/User and Security/Group/User, asked through the connector. A list hands out many people in one answer: its
 * id is `list`. A person reading their own page on a site is not written.
 *
 * GIVEN OR REFUSED is read when the request ends, from the answer's status and from the permission MODX itself asks for:
 * the processor's own $permission, or the page's.
 */

namespace Pustak\Modx;

final class SecurityLine
{
    private const PAGES = ['security/user' => 'view_user', 'security/user/index' => 'view_user', 'security/user/update' => 'edit_user'];
    private const PROCESSOR = '#^(?:MODX/Revolution/Processors/)?(Security/(?:Group/)?User/[A-Za-z/]+)$#i';

    /** What a request asks for: [act, ids, the permission it needs, or null where MODX has no such processor], or null. */
    public static function asked(array $request, bool $connector): ?array
    {
        $action = $request[$connector ? 'action' : 'a'] ?? '';
        if (!is_string($action)) {
            return null;
        }
        $action = trim(str_replace('\\', '/', $action), '/');
        if (!$connector) {
            $permission = self::PAGES[strtolower($action)] ?? null;
            return $permission === null ? null : ['open', self::ids($request), $permission];
        }
        if (!preg_match(self::PROCESSOR, $action, $m)) {
            return null;
        }
        $parts = array_map('ucfirst', explode('/', $m[1]));
        $class = 'MODX\\Revolution\\Processors\\' . implode('\\', $parts);
        $permission = class_exists($class) ? (string) (get_class_vars($class)['permission'] ?? '') : null;
        return [stripos((string) end($parts), 'Get') === 0 ? 'open' : 'change', self::ids($request), $permission];
    }

    /** The people a request names, by number; `list` where it names none. */
    private static function ids(array $request): string
    {
        $row = is_string($request['data'] ?? null) ? json_decode($request['data'], true) : null;
        foreach ([$request['users'] ?? null, $request['user'] ?? null, $request['id'] ?? null, is_array($row) ? $row['id'] ?? null : null] as $given) {
            if ((is_string($given) || is_int($given)) && preg_match('/^[1-9]\d*(,[1-9]\d*)*$/D', (string) $given)) {
                return (string) $given;
            }
        }
        return 'list';
    }

    public static function line(string $who, array $asked, bool $given, int $status): string
    {
        [$act, $ids] = $asked;
        return sprintf('security who=%s act=%s tenant=- kind=person id=%s whose=%s answer=%s status=%d',
            preg_replace('/[^\w.@+-]/', '_', $who) ?: '-', $act, $ids, $ids, $given ? 'given' : 'refused', $status);
    }

    /** From OnMODXInit: watch this request, and write its line when it ends. */
    public static function watch(\MODX\Revolution\modX $modx): void
    {
        static $watching = false;
        $at = static fn(string $path): bool => dirname((string) realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''))) === rtrim((string) realpath($path), '/');
        if ($watching || PHP_SAPI === 'cli' || !(($connector = $at(MODX_CONNECTORS_PATH)) || $at(MODX_MANAGER_PATH))) {
            return;
        }
        $asked = self::asked($_REQUEST, $connector);
        if ($asked === null) {
            return;
        }
        $watching = true;
        require_once __DIR__ . '/Trace.php';
        register_shutdown_function(static function () use ($modx, $asked): void {
            $status = (int) http_response_code();
            $user = $modx->user;
            $known = $user && $user->get('id') && $user->hasSessionContext('mgr');
            $given = $known && $status < 400 && $asked[2] !== null && ($asked[2] === '' || $modx->hasPermission($asked[2]));
            error_log(Trace::prefix() . self::line($known ? (string) $user->get('username') : '-', $asked, $given, $status));
        });
    }
}
