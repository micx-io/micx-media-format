<?php

declare(strict_types=1);

namespace Micx\MediaFormat\Server;

use enshrined\svgSanitize\Sanitizer;
use Micx\MediaFormat\MediaType;

final class Converter
{
    private const SRGB_PROFILE = __DIR__ . '/../profiles/sRGB_v4_ICC_preference_displayclass.icc';

    private string $extension;
    private string $filename;
    private string $mime;
    private string $kind;
    private float $started;
    private bool $strip;
    private array $pages = [];

    public function __construct(private readonly string $dir)
    {
        $this->started = microtime(true);
    }

    public function convert(string $uploadedFile, array $request): string
    {
        $filename = $request['filename'] ?? null;
        if (!is_string($filename) || $filename === '' || strlen($filename) > 240
            || preg_match('~[/\\\\\x00-\x1f\x7f]~', $filename)) {
            throw new ConversionException('Invalid source filename', 'validate');
        }
        $this->filename = $filename;
        $this->extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $this->mime = MediaType::mime($this->extension);
        $this->kind = MediaType::kind($this->extension);
        $formats = $this->validateRequest($request);
        $this->strip = $request['stripMetadata'] ?? true;
        $source = $this->dir . '/source.' . $this->extension;
        if (!move_uploaded_file($uploadedFile, $source)) {
            throw new ConversionException('Cannot stage uploaded media', 'upload');
        }
        $this->validateContent($source, $request['mimeType'] ?? null);

        // Dokumente einmal öffnen und für Vorschau/Text gemeinsam als PDF nutzen.
        $pdf = null;
        $pageCount = null;
        $dimensions = null;
        $text = null;
        $original = $source;
        if ($this->kind === 'document') {
            $pdf = $this->documentPdf($source);
            $info = $this->run(['pdfinfo', $pdf], 'pdfinfo');
            if (!preg_match('/^Pages:\s+([1-9][0-9]*)/m', $info, $match)) {
                throw new ConversionException('Cannot determine PDF page count', 'pdfinfo');
            }
            $pageCount = (int) $match[1];
            if ($pageCount > 10000) {
                throw new ConversionException('PDF exceeds 10000 pages', 'pdfinfo');
            }
            if ($request['extractText'] ?? false) {
                $txt = $this->dir . '/text.txt';
                $this->run(['pdftotext', '-enc', 'UTF-8', $pdf, $txt], 'extractText');
                if (!is_file($txt) || filesize($txt) > 2 * 1024 * 1024) {
                    throw new ConversionException('Missing extracted text or 2 MiB limit exceeded', 'extractText');
                }
                $text = file_get_contents($txt);
            }
            $dimensions = $this->dimensions($this->renderPage($pdf, 1));
        } elseif ($this->kind === 'image') {
            if ($this->extension === 'svg') {
                $original = $this->sanitizeSvg($source);
                $raster = $this->dir . '/svg.png';
                $this->run(['rsvg-convert', '--keep-aspect-ratio', '-o', $raster, $original], 'renderSvg');
            } else {
                $raster = $source;
            }
            $normalized = $this->dir . '/normalized.png';
            // Eingebettete Profile zuerst per LCMS nach sRGB konvertieren.
            // Profilfreie Bilder zunächst in den sRGB-Farbraum überführen.
            $colorArgs = $this->colorProfileArguments($raster . '[0]');
            $command = array_merge($this->imageCommand(), [
                $raster . '[0]', '-auto-orient',
            ], $colorArgs);
            $command[] = $normalized;
            $this->run($command, 'decodeImage');
            $dimensions = $this->dimensions($normalized);
            $this->pages[1] = $normalized;
            if (($request['includeOriginal'] ?? false) && $this->strip && $this->extension !== 'svg') {
                $original = $this->dir . '/original.' . $this->extension;
                // Erhält das Originalformat; bei GIF/TIFF auch weitere Frames/Seiten.
                $this->run(array_merge($this->imageCommand(), [
                    $source, '-auto-orient',
                ], $colorArgs, [$original]), 'stripOriginalMetadata');
            }
        }

        $manifest = [
            'version' => 1, 'sourceMimeType' => $this->mime, 'sourceDimensions' => $dimensions,
            'pageCount' => $pageCount, 'text' => $text, 'files' => [], 'original' => null,
        ];
        $zipPath = $this->dir . '/result.zip';
        $zip = new \ZipArchive();
        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new ConversionException('Cannot create result ZIP', 'zip');
        }
        $total = 0;
        try {
            if ($request['includeOriginal'] ?? false) {
                $manifest['original'] = $this->addFile(
                    $zip, $original, 'original.bin', $this->filename, $this->mime,
                    $this->kind === 'image' ? $dimensions : null, $total,
                );
            }
            foreach ($formats as $i => $format) {
                $name = $format['name'];
                $page = $format['page'] ?? 1;
                if ($this->kind === 'download' || ($this->kind === 'image' && $page !== 1)
                    || ($pageCount !== null && $page > $pageCount)) {
                    throw new ConversionException('Requested page or conversion is unavailable', 'render', $name);
                }
                $input = $this->pages[$page] ?? $this->renderPage($pdf, $page);
                $outExtension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
                $out = $this->dir . '/output-' . $i . '.' . $outExtension;
                $resize = ($format['width'] ?? '') . 'x' . ($format['height'] ?? '');
                $command = array_merge($this->imageCommand(), [$input]);
                if ($resize !== 'x') {
                    $command = array_merge($command, ['-resize', $resize . (($format['upscale'] ?? false) ? '' : '>')]);
                }
                // Normalisierte Bilder und PDF-Raster liegen in sRGB vor.
                // Das ICC-Profil bleibt auch bei stripMetadata=true erhalten.
                $command = array_merge($command, $this->targetProfileArguments());
                if (isset($format['quality'])) {
                    $command = array_merge($command, ['-quality', (string) $format['quality']]);
                }
                $command[] = $out;
                $this->run($command, 'convert', $name);
                $manifest['files'][$name] = $this->addFile(
                    $zip, $out, "files/$name", $name, MediaType::mime($outExtension),
                    $this->dimensions($out), $total,
                );
            }
            if (!$zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE))) {
                throw new ConversionException('Cannot write result manifest', 'zip');
            }
        } catch (\Throwable $e) {
            $zip->close();
            throw $e;
        }
        if (!$zip->close()) {
            throw new ConversionException('Cannot finalize result ZIP', 'zip');
        }
        return $zipPath;
    }

    private function validateRequest(array $request): array
    {
        $formats = $request['formats'] ?? [];
        if (!is_array($formats) || !array_is_list($formats) || count($formats) > 24) {
            throw new ConversionException('Expected at most 24 output formats', 'validate');
        }
        foreach (['extractText', 'includeOriginal', 'stripMetadata'] as $key) {
            if (array_key_exists($key, $request) && !is_bool($request[$key])) {
                throw new ConversionException("Invalid boolean option: $key", 'validate');
            }
        }
        if (($request['extractText'] ?? false) && $this->kind !== 'document') {
            throw new ConversionException('Text extraction requires a document', 'validate');
        }
        $names = [];
        foreach ($formats as $format) {
            $name = is_array($format) ? ($format['name'] ?? null) : null;
            if (!is_string($name)
                || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9_.-]{0,159}\z/', $name)
                || str_contains($name, '..') || isset($names[strtolower($name)])
                || !in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), ['jpg','jpeg','png','webp','gif','avif','tiff','tif'], true)) {
                throw new ConversionException('Invalid or duplicate output filename', 'validate', is_string($name) ? $name : null);
            }
            $names[strtolower($name)] = true;
            if (array_diff(array_keys($format), ['name','width','height','quality','upscale','page'])) {
                throw new ConversionException('Unsupported output option', 'validate', $name);
            }
            foreach (['width' => 8192, 'height' => 8192, 'quality' => 100, 'page' => 10000] as $key => $limit) {
                if (array_key_exists($key, $format) && (!is_int($format[$key]) || $format[$key] < 1 || $format[$key] > $limit)) {
                    throw new ConversionException("Invalid $key (1–$limit)", 'validate', $name);
                }
            }
            if (array_key_exists('upscale', $format) && !is_bool($format['upscale'])) {
                throw new ConversionException('Invalid upscale option', 'validate', $name);
            }
        }
        return $formats;
    }

    private function validateContent(string $source, mixed $expected): void
    {
        if ($expected !== null && (!is_string($expected) || strtolower($expected) !== $this->mime)) {
            throw new ConversionException("Expected MIME type does not match filename ({$this->mime})", 'validate');
        }
        $detected = (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $allowed = match ($this->extension) {
            'svg' => ['image/svg+xml', 'application/xml', 'text/xml', 'text/plain'],
            'doc', 'xls', 'ppt' => [$this->mime, 'application/x-ole-storage', 'application/CDFV2', 'application/vnd.ms-office'],
            'docx','xlsx','pptx','odt','ods','odp' => [$this->mime, 'application/zip', 'application/x-zip-compressed'],
            'zip' => ['application/zip', 'application/x-zip-compressed'],
            'json' => ['application/json', 'text/plain'],
            'avi' => ['video/x-msvideo', 'video/avi'],
            'mp4' => ['video/mp4', 'application/mp4'],
            default => [$this->mime],
        };
        if (!in_array($detected, $allowed, true)) {
            throw new ConversionException("Detected MIME $detected, expected {$this->mime}", 'validate');
        }
        if ($this->extension === 'json') {
            json_decode(file_get_contents($source), true, flags: JSON_THROW_ON_ERROR);
        }
    }

    private function sanitizeSvg(string $source): string
    {
        $data = file_get_contents($source);
        if (preg_match('/<!DOCTYPE|<!ENTITY/i', $data)) {
            throw new ConversionException('SVG DTD/entities are not allowed', 'sanitizeSvg');
        }
        $sanitizer = new Sanitizer();
        $sanitizer->removeRemoteReferences(true);
        $safe = $sanitizer->sanitize($data);
        if ($safe === false || $safe === '') {
            throw new ConversionException('Invalid SVG document', 'sanitizeSvg');
        }
        $path = $this->dir . '/sanitized.svg';
        if (file_put_contents($path, $safe) !== strlen($safe)) {
            throw new ConversionException('Cannot stage sanitized SVG', 'sanitizeSvg');
        }
        return $path;
    }

    private function documentPdf(string $source): string
    {
        if ($this->extension === 'pdf') {
            return $source;
        }
        // Makros auf höchster Sicherheitsstufe; separates Office-Profil pro Request.
        $profile = $this->dir . '/lo-profile';
        mkdir($profile . '/user', 0700, true);
        file_put_contents($profile . '/user/registrymodifications.xcu',
            '<?xml version="1.0" encoding="UTF-8"?><oor:items xmlns:oor="http://openoffice.org/2001/registry">'
            . '<item oor:path="/org.openoffice.Office.Common/Security/Scripting">'
            . '<prop oor:name="MacroSecurityLevel" oor:op="fuse"><value>3</value></prop></item>'
            . '<item oor:path="/org.openoffice.Office.Writer/Content/Update">'
            . '<prop oor:name="Link" oor:op="fuse"><value>0</value></prop></item></oor:items>');
        $this->run([
            'libreoffice', '-env:UserInstallation=file://' . $profile,
            '--headless', '--nologo', '--nodefault', '--norestore',
            '--convert-to', 'pdf', '--outdir', $this->dir, $source,
        ], 'documentPdf');
        $pdf = $this->dir . '/source.pdf';
        if (!is_file($pdf)) {
            throw new ConversionException('LibreOffice did not produce a PDF', 'documentPdf');
        }
        return $pdf;
    }

    private function renderPage(?string $pdf, int $page): string
    {
        if (isset($this->pages[$page])) {
            return $this->pages[$page];
        }
        if ($pdf === null) {
            throw new ConversionException('Missing document for page rendering', 'renderPage');
        }
        $prefix = $this->dir . '/page-' . $page;
        $this->run([
            'pdftocairo', '-f', (string) $page, '-l', (string) $page,
            '-singlefile', '-png', '-scale-to', '2560', $pdf, $prefix,
        ], 'renderPage');
        return $this->pages[$page] = $prefix . '.png';
    }

    private function dimensions(string $path): array
    {
        $size = is_file($path) ? @getimagesize($path) : false;
        if ($size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > 64_000_000) {
            throw new ConversionException('Invalid or excessive image dimensions: ' . basename($path), 'dimensions');
        }
        return ['width' => $size[0], 'height' => $size[1]];
    }

    private function addFile(
        \ZipArchive $zip, string $file, string $path, string $name, string $mime, ?array $dimensions, int &$total,
    ): array {
        $size = is_file($file) ? filesize($file) : false;
        if ($size === false || $size < 1 || $total + $size > 250 * 1024 * 1024 || !$zip->addFile($file, $path)) {
            throw new ConversionException('Cannot add file or result size limit exceeded', 'zip', $name);
        }
        $total += $size;
        $zip->setCompressionName($path, \ZipArchive::CM_STORE);
        return [
            'filename' => $name, 'path' => $path, 'mimeType' => $mime, 'size' => $size,
            'dimensions' => $dimensions, 'sha256' => hash_file('sha256', $file),
        ];
    }

    /** Convert profiled input without discarding the source ICC information. */
    private function colorProfileArguments(string $source): array
    {
        $profiles = $this->run([
            '/usr/local/imagemagick/bin/magick', 'identify',
            '-limit', 'memory', '192MiB', '-limit', 'map', '384MiB',
            '-limit', 'disk', '768MiB', '-format', '%[profiles]', $source,
        ], 'identifyColorProfile');
        $arguments = preg_match('/(?:^|[\s,])(?:icc|icm)(?:$|[\s,])/i', $profiles)
            ? []
            : ['-colorspace', 'sRGB'];

        return array_merge($arguments, $this->targetProfileArguments());
    }

    /** Apply sRGB before stripping metadata; restore the target ICC afterward. */
    private function targetProfileArguments(): array
    {
        if (!is_readable(self::SRGB_PROFILE)) {
            throw new ConversionException('Missing sRGB ICC profile: ' . self::SRGB_PROFILE, 'colorProfile');
        }
        $arguments = ['-profile', self::SRGB_PROFILE];
        if ($this->strip) {
            $arguments = array_merge($arguments, ['-strip', '-profile', self::SRGB_PROFILE]);
        }
        return $arguments;
    }

    private function imageCommand(): array
    {
        return ['/usr/local/imagemagick/bin/magick', '-limit', 'memory', '192MiB', '-limit', 'map', '384MiB',
            '-limit', 'disk', '768MiB', '-limit', 'area', '64MP', '-limit', 'thread', '2'];
    }

    private function run(array $command, string $operation, ?string $target = null): string
    {
        $seconds = min(60, (int) (200 - (microtime(true) - $this->started)));
        if ($seconds < 1) {
            throw new ConversionException('Conversion time budget exceeded', $operation, $target);
        }
        $stdout = $this->dir . '/stdout';
        $stderr = $this->dir . '/stderr';
        $process = proc_open(array_merge(['timeout', '--kill-after=3s', $seconds . 's'], $command), [
            0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w'],
        ], $pipes, $this->dir, ['PATH' => '/usr/local/bin:/usr/bin:/bin', 'HOME' => $this->dir, 'TMPDIR' => $this->dir, 'LC_ALL' => 'C.UTF-8']);
        if (!is_resource($process)) {
            throw new ConversionException("Cannot start {$command[0]}", $operation, $target);
        }
        $code = proc_close($process);
        $out = file_get_contents($stdout, false, null, 0, 8192) ?: '';
        if ($code !== 0) {
            $err = file_get_contents($stderr, false, null, 0, 4096) ?: $out;
            $err = str_replace($this->dir, '[workspace]', $err);
            throw new ConversionException("{$command[0]} failed (exit $code): $err", $operation, $target, $code, $err);
        }
        return $out;
    }
}
