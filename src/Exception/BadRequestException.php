<?php

declare(strict_types=1);

namespace FastD\Http\Exception;

use InvalidArgumentException;
use Throwable;

/**
 * A malformed HTTP request, such as an unsupported method or URI.
 *
 * Extends InvalidArgumentException so existing callers that catch the generic
 * exception continue to work while entry points can map this specific case to
 * an HTTP 400 response.
 */
class BadRequestException extends InvalidArgumentException
{
    public function __construct(string $message, int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }
}
