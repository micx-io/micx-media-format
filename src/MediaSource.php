<?php

declare(strict_types=1);

namespace Micx\MediaFormat;

final readonly class MediaSource
{
    private function __construct(
        public string $filename,
        public ?string $mimeType,
        private ?string $data,
        private ?string $file,
    ) {
        if ($filename === '' || strlen($filename) > 240 || preg_match('~[/\\\\\x00-\x1f\x7f]~', $filename)) {
            throw new \InvalidArgumentException('Invalid media filename: ' . json_encode($filename));
        }
    }

    /**
     * Supply binary bytes and an optional expected MIME type.
     * @throws \InvalidArgumentException For an invalid filename.
     * @example $source = MediaSource::fromData($bytes, 'photo.jpg');
     * @see MediaFormatClient::convert()
     */
    public static function fromData(string $data, string $filename, ?string $mimeType = null): self
    {
        return new self($filename, $mimeType, $data, null);
    }

    /**
     * Supply a readable local file, optionally overriding its filename.
     * @throws \InvalidArgumentException For an unreadable file or invalid filename.
     * @example $source = MediaSource::fromFile('/tmp/photo.jpg');
     * @see self::fromData()
     */
    public static function fromFile(string $file, ?string $filename = null, ?string $mimeType = null): self
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new \InvalidArgumentException("Cannot read media source file: $file");
        }
        return new self($filename ?? basename($file), $mimeType, null, $file);
    }

    /** @internal */
    public function multipart(): \CURLFile|\CURLStringFile
    {
        $size = $this->file === null ? strlen($this->data ?? '') : filesize($this->file);
        if ($size === false || $size < 1 || $size > 50 * 1024 * 1024) {
            throw new \InvalidArgumentException("Invalid source size for {$this->filename}: $size (limit 50 MiB)");
        }
        return $this->file === null
            ? new \CURLStringFile($this->data, $this->filename, $this->mimeType ?? 'application/octet-stream')
            : new \CURLFile($this->file, $this->mimeType ?? 'application/octet-stream', $this->filename);
    }
}
