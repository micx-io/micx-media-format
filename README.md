# MICX Media Format

Apache HTTP conversion service and independent PHP SDK, following the
Leuffen Jekyll Builder repository layout. The SDK needs only PHP, cURL and
ZIP; ImageMagick, Poppler, LibreOffice and SVG validation run in the
container. No storage, subscription or AI credentials are required.

## SDK

Install `micx/media-format:dev-main`.

```php
use Micx\MediaFormat\MediaFormatClient;
use Micx\MediaFormat\MediaSource;

$client = new MediaFormatClient('http://media-format');
$result = $client->convert(
    MediaSource::fromData($bytes, 'photo.jpg'),
    [
        ['name' => 'large.webp', 'width' => 1440, 'quality' => 90],
        ['name' => 'small.webp', 'width' => 414],
    ],
    includeOriginal: true,
);

$media = $result->get('large.webp');
$bytes = $media->getRaw();
$dimensions = $media->getDimensions();
$original = $result->getOriginal();
```

Use `MediaSource::fromFile('/tmp/photo.jpg')` for a local file. The optional
`mimeType` is an expectation checked by the service. `getRaw($filename)`
is a shortcut. `getFiles()` returns all named outputs; `saveToDir()` saves
those outputs without overwriting existing files. The optional original
can be saved separately with `getOriginal()->saveAs()`. The result owns
a temporary ZIP; the SDK reads entries on demand and validates checksums.

| Option | Default | Meaning |
| --- | --- | --- |
| name | required | Output filename and format |
| width, height | omitted | Maximum dimensions; aspect ratio preserved |
| quality | encoder default | 1–100 |
| upscale | false | Allow enlargement |
| page | 1 | Document page, one-based |
| includeOriginal | false | Include validated original |
| stripMetadata | true | Remove raster metadata except the sRGB ICC profile; original raster may be re-encoded |
| extractText | false | Extract document text, no OCR |

`getSourceDimensions()` reports the oriented raster dimensions or first
PDF-page raster size. `getSourceMimeType()` returns the validated media
type; `getPageCount()` and `getText()` are nullable. Output files expose
filename, MIME type, size, SHA-256, width and height.

PDF/Office originals are format-validated, not guaranteed free of active
content. SVG originals are sanitized even when stripMetadata is false.
Raster outputs use the bundled sRGB v4 ICC preference display profile from
MICX Media Store by default. Embedded source profiles are converted with
LCMS before metadata removal; the sRGB ICC profile is retained in formats
that support it.
ZIP/video downloads receive type checks, not malware scanning. Crop and
rotation are not part of this version.

## HTTP and deployment

`POST /convert` accepts multipart fields `source` (file) and `request`
(JSON with filename, optional mimeType, formats and options). Success is
a ZIP with `manifest.json`, `files/<name>` and optional `original.bin`.
Errors are HTTP JSON with sourceFilename, targetFilename, operation,
exitCode, detail and error. The SDK exposes these in MediaFormatException.
`GET /health` checks HTTP availability.

Build with `docker build -f container/Dockerfile .`. The image is published
to GHCR on main. Keep the service on a dedicated internal Docker network
without public port, outbound internet or secret mounts. Apply resource
limits, a non-root Apache worker and normal container security updates.
The container is a defense boundary, not a guarantee against malicious
documents. In production isolate it from other internal services as well.

Limits: 50 MiB source, 24 outputs, 8192 px requested dimensions, 250 MiB
uncompressed media, 2 MiB extracted text, 200-second processing budget.
