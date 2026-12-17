<?php
/**
 * Application.php — this application's rendered configuration, and the caller its door admits.
 *
 * `config()` reads `core/config/application.php`, which infra renders per ground (environment,
 * commit, the estate identity directory, client_identity_trusted …). `acceptedClient()` names the
 * caller from its client certificate. MODx presents no badge of its own: the application badge
 * was retired in favour of the certificate (claude-shared design/badge-old-shape-retirement.md,
 * step 4), and nothing outside MODx accepted MODx's badge by then.
 *
 * WHY A RENDERED FILE AND NOT AN ENVIRONMENT VARIABLE — measured, not assumed. `grep getenv`
 * over the PHP in this repository returns hits only in tests/ and CLI scripts: the application
 * PHP-FPM serves reads no environment at all. A value rendered there produces no error, no log
 * line and no effect. It would look done and be inert.
 *
 * WHY NOT A SYSTEM SETTING. Settings live in `modx_system_settings`, and a restore loads
 * production's dump whole, so a per-ground value kept there arrives on every bench as
 * production's. A per-environment value needs a mechanism no restore carries.
 *
 * WHY NOT config.inc.php — MODX's own upgrader rewrites it. Nor config.context.php, which is
 * the host -> context map infra generates from setup/domains.py: two unrelated facts in one file is
 * the thing this estate keeps paying for.
 *
 * SO: `core/config/application.php`, rendered by infra alongside the config templates it already
 * renders. It returns an array. It is under `core/`, which carries MODX's own deny rule, so it is
 * not web-readable; it is not in the database, so no restore carries it; it is not stock, so no
 * upgrade rewrites it.
 *
 * NO DEFAULT AND NO COMPOSITION. This file never invents a value, never appends an environment to
 * one, and never falls back to a name. The player never knows its ground.
 */
declare(strict_types=1);

namespace Pustak\Modx;

final class Application
{
    /** Cached across a request; a page may read several keys. */
    private static ?array $config = null;

    /**
     * Read the rendered file once per process.
     *
     * @param string|null $corePath MODX_CORE_PATH; injected so tests need no MODX.
     */
    private static function load(?string $corePath = null): void
    {
        if (self::$config !== null) {
            return;
        }
        $base = $corePath ?? (defined('MODX_CORE_PATH') ? MODX_CORE_PATH : '');
        $file = rtrim($base, '/') . '/config/application.php';
        $loaded = null;
        if ($base !== '' && is_readable($file)) {
            /** @noinspection PhpIncludeInspection */
            $loaded = include $file;
        }
        self::$config = is_array($loaded) ? $loaded : [];
    }

    /**
     * The caller named by their CLIENT CERTIFICATE, or null.
     *
     * The owner ruled on 2026-08-14: the application badge is deleted in favour of the
     * certificate — one identity mechanism rather than two. A badge is a shared secret held by
     * every acceptor, so any acceptor could impersonate the presenter; a certificate is held only
     * by the presenter and nginx verifies the chain before this code runs.
     *
     * THE APPLICATION VALIDATES NOTHING. nginx sets `X-Client-Identity: CN=<app>@<environment>`
     * only on a verified chain and overwrites it on every request, so a caller cannot type an
     * identity into a request. That property is the whole security of this design — which is why
     * the suite drills a forged header rather than trusting the sentence.
     *
     * Returns the application part of the CN ('monitoring' from 'CN=monitoring@production'), so
     * the caller lists at each door stay the same words they are today.
     */
    public static function acceptedClient(?string $identity, ?array $allowed = null): ?string
    {
        if (!is_string($identity)) {
            return null;
        }
        $identity = trim($identity);
        if ($identity === '') {
            return null;                          // no verified certificate: nginx leaves it empty
        }
        // A DN can carry several RDNs in either order; take the CN and nothing else.
        if (!preg_match('#(?:^|,)\s*CN\s*=\s*([^,/]+)#i', $identity, $m)) {
            return null;
        }
        $cn = trim($m[1]);
        // <application>@<environment>. The environment is not checked here — a door that cares
        // reads it from its own rendered config, exactly as it does today; this returns WHO.
        $app = strpos($cn, '@') === false ? $cn : substr($cn, 0, strpos($cn, '@'));
        $app = trim($app);
        if ($app === '') {
            return null;
        }
        if ($allowed !== null && !in_array($app, $allowed, true)) {
            return null;                          // admitted at another door is not admitted here
        }
        return $app;
    }

    public static function config(string $key, ?string $corePath = null): ?string
    {
        self::load($corePath);
        $v = self::$config[$key] ?? null;
        if (!is_string($v)) {
            return null;
        }
        $v = trim($v);
        return $v === '' ? null : $v;
    }

    /** Tests only — the cache is per-process and a test changes the file under it. */
    public static function resetForTests(): void
    {
        self::$config = null;
    }
}
