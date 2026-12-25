<?php
/**
 * Trace — one ID for each request, so that one search of the log finds everything that request did.
 *
 * The ID is the trace ID of the W3C `traceparent` header (what OpenTelemetry sends and reads): the
 * caller's where it sent a valid one, else a new one. It goes
 *   - into the answer, as the header X-Request-ID;
 *   - onto the front of every line MODX logs (ErrorLogRegister), and onto one line when the request ends;
 *   - onto each call to a service of the same installation, as `traceparent` (header()), and to nobody else;
 *   - onto the cards that refuse a reader, so a report can name the request.
 *
 * Who served the request — region, host, process — goes to the log and NEVER into an answer. Region and host are
 * OpenTelemetry's own setting, OTEL_RESOURCE_ATTRIBUTES=cloud.region=<region>,host.name=<host>; without it the
 * line says the machine's hostname and region=-.
 *
 * WHERE IT STARTS. A site's page: EdgeContext.php, before MODX is initialised. The manager and the connectors have no
 * such file, so there it starts when the errorLogStream plugin runs, as their context loads: an answer
 * given before that (a page for a database that is down, a connector refusing an unknown context) has no ID.
 *
 * Plain PHP and no package, so it works when a package is what is missing.
 */

namespace Pustak\Modx;

final class Trace
{
    /** @var array{0: string, 1: string}|null [trace ID, span ID] */
    private static ?array $ids = null;
    private static ?string $served = null;
    private static bool $started = false;

    /** The trace ID in a well-formed header, or null. Version 00 ends at the flags; a later one may go on. */
    public static function parse(string $given): ?string
    {
        $ok = preg_match('/^(?!ff)([0-9a-f]{2})-(?!0{32})([0-9a-f]{32})-(?!0{16})[0-9a-f]{16}-[0-9a-f]{2}(-.*)?$/D', $given, $m);
        return $ok && !($m[1] === '00' && isset($m[3])) ? $m[2] : null;
    }

    private static function ids(): array
    {
        // On the command line it is in the environment, put there by whoever started the run.
        return self::$ids ??= [
            self::parse(PHP_SAPI === 'cli' ? (string) getenv('TRACEPARENT') : (string) ($_SERVER['HTTP_TRACEPARENT'] ?? ''))
                ?? bin2hex(random_bytes(16)),
            bin2hex(random_bytes(8)),
        ];
    }

    /** What X-Request-ID says and a refusal shows. */
    public static function id(): string { return self::ids()[0]; }

    /** The header line for a call to a service of the same installation. */
    public static function header(): string { return 'traceparent: 00-' . implode('-', self::ids()) . '-01'; }

    /** What stands in front of a log line. On the command line, the IDs alone: a deploy's output is read by others. */
    public static function prefix(): string
    {
        [$trace, $span] = self::ids();
        if (PHP_SAPI === 'cli') {
            return "trace=$trace span=$span ";
        }
        if (self::$served === null) {
            $set = [];
            foreach (explode(',', (string) getenv('OTEL_RESOURCE_ATTRIBUTES')) as $pair) {
                [$k, $v] = explode('=', $pair, 2) + [1 => ''];
                $set[trim($k)] = preg_replace('/\s+/', '_', trim(rawurldecode($v)));
            }
            self::$served = 'region=' . (($set['cloud.region'] ?? '') ?: '-')
                . ' host=' . (($set['host.name'] ?? '') ?: (gethostname() ?: '-'))
                . ' pid=' . getmypid() . ' thread=main ';
        }
        return "trace=$trace span=$span " . self::$served;
    }

    /** Give this request's answer its ID, and write one line when it ends. Once, however often it is called. */
    public static function start(): void
    {
        if (self::$started || PHP_SAPI === 'cli') {
            return;
        }
        self::$started = true;
        if (!headers_sent()) {
            header('X-Request-ID: ' . self::id());
        }
        // Registered from inside a shutdown function, so it runs after those that still send the answer. The query is
        // left out: it can hold a sign-in code or a reader's words.
        register_shutdown_function(static function (): void {
            register_shutdown_function(static function (): void {
                error_log(sprintf('%srequest %s %s %d %dms', self::prefix(), $_SERVER['REQUEST_METHOD'] ?? '-',
                    strtok((string) ($_SERVER['REQUEST_URI'] ?? '-'), '?'), (int) http_response_code(),
                    (int) ((microtime(true) - (float) ($_SERVER['REQUEST_TIME_FLOAT'] ?? microtime(true))) * 1000)));
            });
        });
    }
}
