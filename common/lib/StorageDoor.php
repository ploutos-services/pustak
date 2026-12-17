<?php
/**
 * StorageDoor — the Storage service's four calls a media library needs, under this ground's certificate:
 * upload, list, download, release. claude-shared design/modx-many-machines-skunkworks.md, part 2.
 *
 * WHO WE ARE: the ground's client certificate (StorageIdentity, Application's `estate_identity_dir`).
 * WHICH ENVIRONMENT: the certificate's own CN, modx@<env>, as storeProtectedFile reads it: the door pins
 * every write and release to that pair, so no setting can be a truer source.
 * The door's routes (infra's, storage/main.py): POST /v1/files, GET /v1/files,
 * GET /v1/files/by-sha1/{sha1}/download, DELETE /v1/files/{uuid}.
 */

namespace Pustak\Modx;

require_once __DIR__ . '/Application.php';
require_once __DIR__ . '/StorageIdentity.php';

final class StorageDoor
{
    private string $base;
    private array $ident;
    public string $env;

    public function __construct(string $base, ?string $identityDir = null)
    {
        $base = rtrim(trim($base), '/');
        if (stripos($base, 'https://') !== 0) {
            throw new \RuntimeException("storage.base_url is '$base': the door takes a client certificate, so https only");
        }
        $this->base = $base;
        $dir = $identityDir ?? (string) Application::config('estate_identity_dir');
        [$path, $ident, $note] = StorageIdentity::curlOptions($dir);
        if ($path === StorageIdentity::NONE) {
            throw new \RuntimeException('no identity for the storage door: ' . (string) $note);
        }
        $this->ident = $ident;
        $crt = @openssl_x509_parse((string) @file_get_contents(rtrim($dir, '/') . '/cert.pem'));
        if (!is_array($crt) || !preg_match('/^modx@([A-Za-z0-9_-]+)$/', (string) ($crt['subject']['CN'] ?? ''), $m)) {
            throw new \RuntimeException("cannot read this ground's environment off the certificate in $dir");
        }
        $this->env = $m[1];
    }

    /** One call: [http status, body]. */
    private function call(string $method, string $path, array $opts = []): array
    {
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, $this->ident + $opts + [
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT        => 120,
        ]);
        $body = curl_exec($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException("storage door: $method $path had no answer ($err)");
        }
        return [$http, (string) $body];
    }

    /** Upload bytes from a local file under a name; answers the door's record (uuid, sha1, ...). */
    public function upload(string $file, string $name, array $meta, string $by): array
    {
        [$http, $body] = $this->call('POST', '/v1/files', [CURLOPT_POSTFIELDS => [
            'file'        => new \CURLFile($file, null, $name),
            'environment' => $this->env,
            'uploaded_by' => $by,
            'meta'        => json_encode($meta),
        ]]);
        $rec = json_decode($body, true);
        if ($http < 200 || $http >= 300 || !is_array($rec) || !preg_match('/^[0-9a-f]{40}$/', (string) ($rec['sha1'] ?? ''))) {
            throw new \RuntimeException("storage door refused the upload of '$name' (http $http): " . substr($body, 0, 200));
        }
        if (strtolower((string) $rec['sha1']) !== sha1_file($file)) {
            throw new \RuntimeException("storage door answered sha1 {$rec['sha1']} for '$name', not the sha1 of the bytes sent");
        }
        return $rec;
    }

    /** Every live hold of modx in this environment, newest first. */
    public function list(): array
    {
        $all = [];
        for ($offset = 0; ; $offset += 500) {
            $q = http_build_query(['system_id' => 'modx', 'environment' => $this->env, 'limit' => 500, 'offset' => $offset]);
            [$http, $body] = $this->call('GET', "/v1/files?$q");
            $page = json_decode($body, true)['files'] ?? null;
            if ($http !== 200 || !is_array($page)) {
                throw new \RuntimeException("storage door refused the listing (http $http): " . substr($body, 0, 200));
            }
            array_push($all, ...$page);
            if (count($page) < 500) {
                return $all;
            }
        }
    }

    /** The bytes of a blob by its sha1. */
    public function download(string $sha1): string
    {
        [$http, $body] = $this->call('GET', '/v1/files/by-sha1/' . rawurlencode($sha1) . '/download');
        if ($http !== 200) {
            throw new \RuntimeException("storage door refused the download of $sha1 (http $http)");
        }
        return $body;
    }

    /** Release one hold by its uuid. */
    public function release(string $uuid): void
    {
        [$http, $body] = $this->call('DELETE', '/v1/files/' . rawurlencode($uuid) . '?'
            . http_build_query(['system_id' => 'modx', 'environment' => $this->env, 'actor' => 'modx:media-library']));
        if ($http < 200 || $http >= 300) {
            throw new \RuntimeException("storage door refused the release of $uuid (http $http): " . substr($body, 0, 200));
        }
    }
}
