<?php

declare(strict_types=1);

namespace App\Modules\Problems\Services\Package;

use ZipArchive;

/**
 * Reads a problem package zip without trusting it (brief §9: path traversal, links, zip bombs).
 *
 * Nothing is extracted to disk: entries are read into memory by name, and only names matching a strict pattern
 * are accepted, so `../`, absolute paths, backslashes and NUL bytes never reach a file system. Symlinks, devices,
 * encrypted and unusually compressed entries are refused. Sizes in the zip headers are only a first filter: every
 * entry is read with a hard cap, so an archive that lies about its sizes stops at the cap.
 */
final class PackageArchive
{
    public const MAX_ENTRIES = 2100;

    public const MAX_FILE_BYTES = 32 * 1024 * 1024;

    public const MAX_TOTAL_BYTES = 128 * 1024 * 1024;

    /** Compression ratio above which a large entry is treated as a bomb. Text tests compress well, not this well. */
    public const MAX_RATIO = 200;

    public const NAME = '#^[A-Za-z0-9_-][A-Za-z0-9._-]{0,63}(/[A-Za-z0-9_-][A-Za-z0-9._-]{0,63}){0,2}$#';

    /**
     * @return array<string, string> path → bytes
     *
     * @throws InvalidPackage
     */
    public static function read(string $zipPath, int $maxFileBytes = self::MAX_FILE_BYTES, int $maxTotalBytes = self::MAX_TOTAL_BYTES): array
    {
        // A corrupted entry makes the zip stream warn (e.g. "Zlib error: data error"): that is a bad package,
        // not a server error. Found by the fuzz test.
        set_error_handler(static function (int $severity, string $message): never {
            throw InvalidPackage::because('corrupted archive: '.preg_replace('/^\w+\(\): /', '', $message));
        }, E_WARNING | E_NOTICE);
        try {
            $zip = new ZipArchive;
            $opened = $zip->open($zipPath, ZipArchive::RDONLY | ZipArchive::CHECKCONS);
            if ($opened !== true) {
                throw InvalidPackage::because('not a valid zip archive');
            }
            try {
                return self::entries($zip, $maxFileBytes, $maxTotalBytes);
            } finally {
                $zip->close();
            }
        } finally {
            restore_error_handler();
        }
    }

    /** @return array<string, string> */
    private static function entries(ZipArchive $zip, int $maxFileBytes, int $maxTotalBytes): array
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw InvalidPackage::because('too many entries (at most '.self::MAX_ENTRIES.')');
        }
        $files = [];
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i, ZipArchive::FL_UNCHANGED);
            if ($stat === false) {
                throw InvalidPackage::because("entry {$i} is unreadable");
            }
            $name = $stat['name'];
            if (self::ignored($name)) {
                continue;
            }
            $isDir = str_ends_with($name, '/');
            $path = $isDir ? substr($name, 0, -1) : $name;
            if (preg_match(self::NAME, $path) !== 1 || self::hasDotSegment($path)) {
                throw InvalidPackage::because('entry name not allowed: '.self::printable($name));
            }
            self::assertRegular($zip, $i, $name);
            if ($isDir) {
                continue;
            }
            if ($stat['encryption_method'] !== 0) {
                throw InvalidPackage::because("encrypted entry: {$name}");
            }
            if (! in_array($stat['comp_method'], [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)) {
                throw InvalidPackage::because("unsupported compression in {$name}");
            }
            if (isset($files[$name])) {
                throw InvalidPackage::because("duplicate entry: {$name}");
            }
            $declared = $stat['size'];
            if ($declared > $maxFileBytes) {
                throw InvalidPackage::because("{$name} is larger than {$maxFileBytes} bytes");
            }
            if ($declared > 1024 * 1024 && $declared > self::MAX_RATIO * max(1, $stat['comp_size'])) {
                throw InvalidPackage::because("{$name} is compressed suspiciously well (zip bomb?)");
            }
            $bytes = self::readCapped($zip, $i, $name, min($maxFileBytes, $maxTotalBytes - $total));
            if (strlen($bytes) !== $declared) {
                throw InvalidPackage::because("{$name}: size does not match the zip header");
            }
            $total += strlen($bytes);
            $files[$name] = $bytes;
        }

        return self::stripCommonFolder($files);
    }

    private static function ignored(string $name): bool
    {
        return str_starts_with($name, '__MACOSX/') || basename($name) === '.DS_Store';
    }

    private static function hasDotSegment(string $path): bool
    {
        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..') {
                return true;
            }
        }

        return false;
    }

    /** Only regular files and directories: a Unix mode of a link, device, FIFO or socket is refused. */
    private static function assertRegular(ZipArchive $zip, int $i, string $name): void
    {
        $opsys = 0;
        $attr = 0;
        if (! $zip->getExternalAttributesIndex($i, $opsys, $attr, ZipArchive::FL_UNCHANGED)) {
            throw InvalidPackage::because("entry {$name} has unreadable attributes");
        }
        if ($opsys !== ZipArchive::OPSYS_UNIX) {
            return;
        }
        $type = ($attr >> 16) & 0170000;
        if ($type !== 0 && $type !== 0100000 && $type !== 0040000) {
            throw InvalidPackage::because("{$name} is not a regular file (links are not allowed)");
        }
    }

    private static function readCapped(ZipArchive $zip, int $i, string $name, int $cap): string
    {
        $stream = $zip->getStreamIndex($i, ZipArchive::FL_UNCHANGED);
        if ($stream === false) {
            throw InvalidPackage::because("cannot read {$name}");
        }
        try {
            $bytes = '';
            while (! feof($stream)) {
                $chunk = fread($stream, 1 << 16);
                if ($chunk === false) {
                    throw InvalidPackage::because("cannot read {$name}");
                }
                $bytes .= $chunk;
                if (strlen($bytes) > $cap) {
                    throw InvalidPackage::because('the package unpacks to more than the allowed size');
                }
            }

            return $bytes;
        } finally {
            fclose($stream);
        }
    }

    /**
     * Zipping a folder puts everything under `folder/`: strip it when there is no problem.json at the top.
     *
     * @param  array<string, string>  $files
     * @return array<string, string>
     */
    private static function stripCommonFolder(array $files): array
    {
        if ($files === [] || isset($files['problem.json'])) {
            return $files;
        }
        $first = array_key_first($files);
        $prefix = strstr($first, '/', true);
        if ($prefix === false) {
            return $files;
        }
        $stripped = [];
        foreach ($files as $name => $bytes) {
            if (! str_starts_with($name, $prefix.'/')) {
                return $files;
            }
            $stripped[substr($name, strlen($prefix) + 1)] = $bytes;
        }

        return $stripped;
    }

    private static function printable(string $name): string
    {
        return json_encode(mb_substr($name, 0, 80), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '?';
    }
}
