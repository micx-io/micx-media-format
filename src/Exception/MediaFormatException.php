<?php

declare(strict_types=1);

namespace Micx\MediaFormat\Exception;

final class MediaFormatException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $sourceFilename,
        public readonly ?string $targetFilename = null,
        public readonly ?string $operation = null,
        public readonly ?int $exitCode = null,
        public readonly ?string $detail = null,
        int $httpStatus = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }
}
