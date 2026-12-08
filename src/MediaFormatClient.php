<?php

declare(strict_types=1);

namespace Micx\MediaFormat;

use Micx\MediaFormat\Exception\MediaFormatException;
use Micx\MediaFormat\Helper\ResultArchive;

final class MediaFormatClient
{
    public function __construct(
        private readonly string $baseUrl = 'http://media-format',
        private readonly int $timeout = 240,
    ) {
    }

    /**
     * Convert one source into named outputs in a single HTTP request.
     * @param list<array{name:string,width?:int,height?:int,quality?:int,upscale?:bool,page?:int}> $formats
     * @param bool $extractText Extract document text (no OCR).
     * @param bool $includeOriginal Return validated original; SVG is sanitized.
     * @param bool $stripMetadata Strip raster metadata, including EXIF/GPS.
     * @throws MediaFormatException On service or protocol failure.
     * @example $result = $client->convert(MediaSource::fromFile('photo.jpg'), [['name'=>'small.webp','width'=>414]]);
     * @see MediaFormatResult::get()
     */
    public function convert(
        MediaSource $source,
        array $formats = [],
        bool $extractText = false,
        bool $includeOriginal = false,
        bool $stripMetadata = true,
    ): MediaFormatResult {
        $request = json_encode([
            'filename' => $source->filename, 'mimeType' => $source->mimeType,
            'formats' => $formats, 'extractText' => $extractText,
            'includeOriginal' => $includeOriginal, 'stripMetadata' => $stripMetadata,
        ], JSON_THROW_ON_ERROR);
        $file = $source->multipart();
        $path = tempnam(sys_get_temp_dir(), 'media-format-');
        if ($path === false) {
            throw new MediaFormatException("Cannot allocate result for {$source->filename}", $source->filename);
        }
        $stream = fopen($path, 'wb');
        if ($stream === false) {
            unlink($path);
            throw new MediaFormatException("Cannot open result for {$source->filename}", $source->filename);
        }
        $curl = curl_init(rtrim($this->baseUrl, '/') . '/convert');
        $received = 0;
        $owned = false;
        try {
            curl_setopt_array($curl, [
                CURLOPT_POST => true,
                CURLOPT_POSTFIELDS => ['source' => $file, 'request' => $request],
                CURLOPT_HTTPHEADER => ['Accept: application/zip, application/json'],
                CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => $this->timeout,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use ($stream, &$received): int {
                    $received += strlen($chunk);
                    return $received > 256 * 1024 * 1024 ? 0 : (int) fwrite($stream, $chunk);
                },
            ]);
            $ok = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $type = (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
            if ($ok === false) {
                throw new MediaFormatException(
                    "Media Format request failed for {$source->filename}: " . curl_error($curl),
                    $source->filename, operation: 'http',
                );
            }
            fflush($stream);
            if ($status !== 200 || !str_starts_with($type, 'application/zip')) {
                $error = json_decode(file_get_contents($path, false, null, 0, 16384) ?: '', true);
                $message = is_string($error['error'] ?? null) ? $error['error'] : "Unexpected HTTP $status ($type)";
                $target = $error['targetFilename'] ?? null;
                $operation = $error['operation'] ?? 'http';
                throw new MediaFormatException(
                    "{$source->filename}: " . ($target === null ? '' : "$target: ") . "$operation: $message",
                    $source->filename, $target, $operation,
                    $error['exitCode'] ?? null, $error['detail'] ?? null, $status,
                );
            }
            fclose($stream);
            $stream = null;
            // Die Archive-Instanz hält das ZIP bis zum letzten File-Objekt.
            $archive = new ResultArchive($path);
            $owned = true;
            $result = new MediaFormatResult($archive);
            $expected = array_column($formats, 'name');
            $actual = array_keys($result->getFiles());
            if (array_diff($expected, $actual) || array_diff($actual, $expected)
                || ($result->getOriginal() !== null) !== $includeOriginal) {
                throw new \RuntimeException('Media Format response does not match requested outputs');
            }
            return $result;
        } catch (MediaFormatException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw new MediaFormatException(
                "Invalid Media Format response for {$source->filename}: {$e->getMessage()}",
                $source->filename, operation: 'result', previous: $e,
            );
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            curl_close($curl);
            if (!$owned && is_file($path)) {
                unlink($path);
            }
        }
    }
}
