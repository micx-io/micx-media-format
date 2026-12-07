<?php

declare(strict_types=1);

namespace Micx\MediaFormat;

use Micx\MediaFormat\Helper\ResultArchive;

final class MediaFormatResult
{
    /** @var array<string,MediaFormatFile> */
    private array $files = [];
    private ?MediaFormatFile $original = null;
    private array $manifest;

    /** @internal */
    public function __construct(ResultArchive $archive)
    {
        $m = json_decode($archive->read('manifest.json'), true, flags: JSON_THROW_ON_ERROR);
        if (($m['version'] ?? null) !== 1 || !is_array($m['files'] ?? null)
            || !is_string($m['sourceMimeType'] ?? null)) {
            throw new \RuntimeException('Invalid Media Format result manifest');
        }
        $dimensions = $m['sourceDimensions'] ?? null;
        if ($dimensions !== null && (!is_array($dimensions) || !is_int($dimensions['width'] ?? null)
                || !is_int($dimensions['height'] ?? null) || $dimensions['width'] < 1 || $dimensions['height'] < 1)) {
            throw new \RuntimeException('Invalid source dimensions in Media Format manifest');
        }
        if (isset($m['pageCount']) && (!is_int($m['pageCount']) || $m['pageCount'] < 1)
            || isset($m['text']) && !is_string($m['text'])) {
            throw new \RuntimeException('Invalid document metadata in Media Format manifest');
        }
        $this->manifest = $m;
        $expected = ['manifest.json'];
        foreach ($m['files'] as $name => $meta) {
            if (!is_string($name) || !is_array($meta) || ($meta['filename'] ?? null) !== $name
                || ($meta['path'] ?? null) !== "files/$name") {
                throw new \RuntimeException('Invalid Media Format output manifest entry');
            }
            $this->files[$name] = new MediaFormatFile($archive, $meta);
            $expected[] = "files/$name";
        }
        if (isset($m['original'])) {
            if (($m['original']['path'] ?? null) !== 'original.bin') {
                throw new \RuntimeException('Invalid Media Format original manifest entry');
            }
            $this->original = new MediaFormatFile($archive, $m['original']);
            $expected[] = 'original.bin';
        }
        if (array_diff($archive->names(), $expected) || array_diff($expected, $archive->names())) {
            throw new \RuntimeException('Unexpected files in Media Format ZIP');
        }
    }

    /**
     * Retrieve a named output and metadata without extraction.
     * @throws \OutOfBoundsException If the output does not exist.
     * @example $media = $result->get('large.webp');
     * @see self::getRaw()
     */
    public function get(string $filename): MediaFormatFile
    {
        return $this->files[$filename] ?? throw new \OutOfBoundsException("Media output not found: $filename");
    }

    public function getRaw(string $filename): string
    {
        return $this->get($filename)->getRaw();
    }

    /** @return array<string,MediaFormatFile> */
    public function getFiles(): array
    {
        return $this->files;
    }

    public function getOriginal(): ?MediaFormatFile
    {
        return $this->original;
    }

    /** @return array{width:int,height:int}|null */
    public function getSourceDimensions(): ?array
    {
        return $this->manifest['sourceDimensions'] ?? null;
    }

    public function getSourceMimeType(): string
    {
        return $this->manifest['sourceMimeType'];
    }

    public function getPageCount(): ?int
    {
        return $this->manifest['pageCount'] ?? null;
    }

    public function getText(): ?string
    {
        return $this->manifest['text'] ?? null;
    }

    /**
     * Save all named outputs; original is available separately.
     * @example $result->saveToDir('/tmp/converted');
     * @see MediaFormatFile::saveAs()
     */
    public function saveToDir(string $directory): void
    {
        if (!is_dir($directory) && !mkdir($directory, 0700, true)) {
            throw new \RuntimeException("Cannot create media target directory: $directory");
        }
        foreach ($this->files as $name => $file) {
            $file->saveAs(rtrim($directory, '/') . '/' . $name);
        }
    }
}
