<?php
/**
 * StorageAdapter — a Flysystem adapter whose files are the Storage service's, so a MODx media source built
 * on it keeps nothing on the machine that served the upload (claude-shared
 * design/modx-many-machines-skunkworks.md, part 2). Any machine lists, serves and deletes the same files.
 *
 * WHAT A FILE IS HERE: a live hold of modx in this ground's environment whose `meta.source` names this
 * library. Its PATH is its name, flat: there are no folders, and asking for one is refused with that
 * reason. Two uploads under one name: the newest is the file, and the older stays in Storage for whatever
 * resource refers to its sha1.
 * WHAT IS KEPT WHERE: Storage keeps the name, the type, the size and the bytes. MODx keeps no copy of the
 * list (one owner per fact); it is read from the door on each call.
 * A DELETE is refused while `inUse(sha1)` says a resource refers to the bytes.
 */

namespace Pustak\Modx;

use League\Flysystem\Config;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToCreateDirectory;
use League\Flysystem\UnableToDeleteDirectory;
use League\Flysystem\UnableToDeleteFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnableToWriteFile;
use League\Flysystem\Visibility;

require_once __DIR__ . '/StorageDoor.php';

final class StorageAdapter implements FilesystemAdapter
{
    /** @var callable(string $sha1): bool */
    private $inUse;
    private ?array $files = null;

    public function __construct(private StorageDoor $door, private string $source, callable $inUse)
    {
        $this->inUse = $inUse;
    }

    private static function name(string $path): string
    {
        return trim(str_replace('\\', '/', $path), '/');
    }

    /** name => the newest hold under it, read from the door once per request. */
    private function files(): array
    {
        if ($this->files === null) {
            $this->files = [];
            foreach ($this->door->list() as $f) {
                $meta = is_array($f['meta'] ?? null) ? $f['meta'] : (json_decode((string) ($f['meta'] ?? ''), true) ?: []);
                $name = self::name((string) ($f['original_filename'] ?? ''));
                if (($meta['source'] ?? '') !== $this->source || $name === '' || isset($this->files[$name])) {
                    continue;   // not this library's, or an older upload under a name already seen (newest first)
                }
                $this->files[$name] = $f;
            }
        }
        return $this->files;
    }

    private function file(string $path): ?array
    {
        return $this->files()[self::name($path)] ?? null;
    }

    private function attributes(string $name, array $f): FileAttributes
    {
        return new FileAttributes($name, (int) ($f['size_bytes'] ?? 0), Visibility::PUBLIC,
            strtotime((string) ($f['created_at'] ?? '')) ?: null, (string) ($f['content_type'] ?? '') ?: null,
            ['sha1' => $f['sha1'] ?? '', 'uuid' => $f['uuid'] ?? '']);
    }

    public function sha1(string $path): ?string
    {
        return $this->file($path)['sha1'] ?? null;
    }

    public function fileExists(string $path): bool
    {
        return $this->file($path) !== null;
    }

    public function write(string $path, string $contents, Config $config): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pustak-upload-');
        try {
            if ($tmp === false || file_put_contents($tmp, $contents) === false) {
                throw UnableToWriteFile::atLocation($path, 'could not stage the bytes for the upload');
            }
            $this->upload($tmp, $path);
        } finally {
            if ($tmp !== false) {
                @unlink($tmp);
            }
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'pustak-upload-');
        $out = $tmp === false ? false : fopen($tmp, 'wb');
        try {
            if ($out === false || stream_copy_to_stream($contents, $out) === false) {
                throw UnableToWriteFile::atLocation($path, 'could not stage the bytes for the upload');
            }
            fclose($out);
            $out = false;
            $this->upload($tmp, $path);
        } finally {
            if ($out) {
                fclose($out);
            }
            if ($tmp !== false) {
                @unlink($tmp);
            }
        }
    }

    private function upload(string $file, string $path): void
    {
        $name = self::name($path);
        if ($name === '' || str_contains($name, '/')) {
            throw UnableToWriteFile::atLocation($path, 'this library has no folders: upload at its top');
        }
        try {
            $this->door->upload($file, $name, ['source' => $this->source], 'modx:media-library');
        } catch (\Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
        $this->files = null;
    }

    public function read(string $path): string
    {
        $sha1 = $this->sha1($path);
        if ($sha1 === null) {
            throw UnableToReadFile::fromLocation($path, 'no such file in this library');
        }
        try {
            return $this->door->download($sha1);
        } catch (\Throwable $e) {
            throw UnableToReadFile::fromLocation($path, $e->getMessage(), $e);
        }
    }

    public function readStream(string $path)
    {
        $s = fopen('php://temp', 'w+b');
        fwrite($s, $this->read($path));
        rewind($s);
        return $s;
    }

    public function delete(string $path): void
    {
        $f = $this->file($path);
        if ($f === null) {
            return;   // Flysystem: deleting what is not there is not an error
        }
        if (($this->inUse)((string) $f['sha1'])) {
            throw UnableToDeleteFile::atLocation($path, 'a resource still refers to these bytes (sha1 ' . $f['sha1'] . ')');
        }
        try {
            $this->door->release((string) $f['uuid']);
        } catch (\Throwable $e) {
            throw UnableToDeleteFile::atLocation($path, $e->getMessage(), $e);
        }
        $this->files = null;
    }

    public function deleteDirectory(string $path): void
    {
        throw UnableToDeleteDirectory::atLocation($path, 'this library has no folders');
    }

    public function createDirectory(string $path, Config $config): void
    {
        if (self::name($path) === '') {
            return;   // the top exists
        }
        throw UnableToCreateDirectory::atLocation($path, 'this library has no folders');
    }

    public function setVisibility(string $path, string $visibility): void
    {
        throw UnableToSetVisibility::atLocation($path, 'access to these files is the resource that serves them, not the file');
    }

    public function visibility(string $path): FileAttributes
    {
        return $this->meta($path, 'visibility');
    }

    public function mimeType(string $path): FileAttributes
    {
        return $this->meta($path, 'mimeType');
    }

    public function lastModified(string $path): FileAttributes
    {
        return $this->meta($path, 'lastModified');
    }

    public function fileSize(string $path): FileAttributes
    {
        return $this->meta($path, 'fileSize');
    }

    private function meta(string $path, string $type): FileAttributes
    {
        $f = $this->file($path);
        if ($f === null) {
            throw UnableToRetrieveMetadata::create($path, $type, 'no such file in this library');
        }
        return $this->attributes(self::name($path), $f);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        if (self::name($path) !== '') {
            return;   // no folders: nothing below the top
        }
        foreach ($this->files() as $name => $f) {
            yield $this->attributes($name, $f);
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        throw UnableToMoveFile::fromLocationTo($source, $destination);
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        throw UnableToCopyFile::fromLocationTo($source, $destination);
    }
}
