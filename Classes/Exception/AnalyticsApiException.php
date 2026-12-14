<?php

declare(strict_types=1);

namespace T3G\Analytics\Exception;

final class AnalyticsApiException extends \RuntimeException
{
    public function __construct(
        public readonly string $reason,
        int $code = 0,
        ?\Throwable $previous = null,
        public readonly ?int $statusCode = null,
    ) {
        parent::__construct($reason, $code, $previous);
    }
}
