<?php

declare(strict_types=1);

namespace Micx\MediaFormat\Helper;

/** @internal Shared lifetime of the downloaded ZIP and its file handles. */
final class ResultArchive
{
    private \ZipArchive $zip;
    private bool $opened = false;
    private array $entries = [];

    public function __construct(private readonly string $path)
    {
        $this->zip = new \ZipArchive();
        if ($this->zip->open($path, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('Media Format returned an invalid ZIP');
        }
        $this->opened = true;
        try {
            if ($this->zip->numFiles > 26) {
                throw new \RuntimeException('Media Format ZIP has too many entries');
            }
            $total = 0;
            for ($i = 0; $i < $this->zip->numFiles; $i++) {
                $entry = $this->zip->statIndex($i);
                $name = $entry['name'];
                if (isset($this->entries[$name])
                    || !preg_match('~\A(?:manifest\.json|original\.bin|files/[a-zA-Z0-9][a-zA-Z0-9_.-]{0,159})\z~', $name)
                    || str_contains($name, '..')) {
                    throw new \RuntimeException("Invalid Media Format ZIP entry: $name");
                }
                $total += $entry['size'];
                if ($total > 256 * 1024 * 1024 || ($name === 'manifest.json' && $entry['size'] > 4 * 1024 * 1024)) {
                    throw new \RuntimeException('Media Format ZIP exceeds result size limit');
                }
                $this->entries[$name] = $entry['size'];
            }
        } catch (\Throwable $e) {
            $this->zip->close();
            $this->opened = false;
            throw $e;
        }
    }

    public function names(): array
    {
        return array_keys($this->entries);
    }

    public function size(string $name): int
    {
        return $this->entries[$name] ?? throw new \RuntimeException("Missing Media Format ZIP entry: $name");
    }

    public function read(string $name): string
    {
        $size = $this->size($name);
        $data = $this->zip->getFromName($name);
        if ($data === false || strlen($data) !== $size) {
            throw new \RuntimeException("Cannot read Media Format ZIP entry: $name");
        }
        return $data;
    }

    public function __destruct()
    {
        if ($this->opened) {
            $this->zip->close();
        }
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }
}
