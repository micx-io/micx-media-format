<?php

declare(strict_types=1);

namespace Micx\MediaFormat\Server;

final class ConversionException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $operation,
        public readonly ?string $targetFilename = null,
        public readonly ?int $exitCode = null,
        public readonly ?string $detail = null,
    ) {
        parent::__construct($message);
    }
}
