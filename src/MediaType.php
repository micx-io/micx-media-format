<?php

declare(strict_types=1);

namespace Micx\MediaFormat;

/** Extension catalog, not a content validation API. */
final class MediaType
{
    private const IMAGES = [
        'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'png'=>'image/png',
        'gif'=>'image/gif', 'webp'=>'image/webp', 'avif'=>'image/avif',
        'tiff'=>'image/tiff', 'tif'=>'image/tiff', 'svg'=>'image/svg+xml',
    ];
    private const DOCUMENTS = [
        'pdf'=>'application/pdf', 'txt'=>'text/plain',
        'doc'=>'application/msword', 'xls'=>'application/vnd.ms-excel',
        'ppt'=>'application/vnd.ms-powerpoint',
        'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'odt'=>'application/vnd.oasis.opendocument.text',
        'ods'=>'application/vnd.oasis.opendocument.spreadsheet',
        'odp'=>'application/vnd.oasis.opendocument.presentation',
    ];
    private const DOWNLOADS = [
        'zip'=>'application/zip', 'mp4'=>'video/mp4',
        'avi'=>'video/x-msvideo', 'mov'=>'video/quicktime', 'json'=>'application/json',
    ];

    public static function mime(string $extension): string
    {
        return (self::IMAGES + self::DOCUMENTS + self::DOWNLOADS)[strtolower($extension)]
            ?? throw new \InvalidArgumentException("Unsupported media extension: $extension");
    }

    public static function kind(string $extension): string
    {
        $extension = strtolower($extension);
        self::mime($extension);
        return isset(self::IMAGES[$extension]) ? 'image'
            : (isset(self::DOCUMENTS[$extension]) ? 'document' : 'download');
    }
}
