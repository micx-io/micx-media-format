<?php

declare(strict_types=1);

namespace Micx\MediaFormat;

use Micx\MediaFormat\Helper\ResultArchive;

final readonly class MediaFormatFile
{
    /** @internal */
    public function __construct(private ResultArchive $archive, private array $meta)
    {
        if (!is_string($meta['filename'] ?? null) || !is_string($meta['path'] ?? null)
            || !is_string($meta['mimeType'] ?? null) || !is_int($meta['size'] ?? null)
            || !is_string($meta['sha256'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/', $meta['sha256'])
            || $archive->size($meta['path']) !== $meta['size']) {
            throw new \RuntimeException('Invalid Media Format file manifest');
        }
        $d = $meta['dimensions'] ?? null;
        if ($d !== null && (!is_int($d['width'] ?? null) || !is_int($d['height'] ?? null)
                || $d['width'] < 1 || $d['height'] < 1)) {
            throw new \RuntimeException("Invalid dimensions for {$meta['filename']}");
        }
    }

    /**
     * Read binary bytes without extracting a local file; verify SHA-256.
     * @throws \RuntimeException For a corrupt archive entry.
     * @example $store->object('large.webp')->put($media->getRaw());
     * @see self::saveAs()
     */
    public function getRaw(): string
    {
        $data = $this->archive->read($this->meta['path']);
        if (hash('sha256', $data) !== $this->getSha256()) {
            throw new \RuntimeException("Media Format checksum mismatch: {$this->getFilename()}");
        }
        return $data;
    }

    /** @return array{width:int,height:int}|null */
    public function getDimensions(): ?array
    {
        return $this->meta['dimensions'] ?? null;
    }

    public function getWidth(): ?int
    {
        return $this->getDimensions()['width'] ?? null;
    }

    public function getHeight(): ?int
    {
        return $this->getDimensions()['height'] ?? null;
    }

    public function getFilename(): string
    {
        return $this->meta['filename'];
    }

    public function getMimeType(): string
    {
        return $this->meta['mimeType'];
    }

    public function getSize(): int
    {
        return $this->meta['size'];
    }

    public function getSha256(): string
    {
        return $this->meta['sha256'];
    }

    /**
     * Save to a new file without overwriting existing files.
     * @throws \RuntimeException On write or archive integrity failure.
     * @example $media->saveAs('/tmp/large.webp');
     * @see self::getRaw()
     */
    public function saveAs(string $file): void
    {
        $data = $this->getRaw();
        $stream = @fopen($file, 'xb');
        if ($stream === false) {
            throw new \RuntimeException("Cannot create media file: $file");
        }
        try {
            if (fwrite($stream, $data) !== strlen($data)) {
                throw new \RuntimeException("Incomplete media write: $file");
            }
        } catch (\Throwable $e) {
            fclose($stream);
            unlink($file);
            throw $e;
        }
        fclose($stream);
    }
}
