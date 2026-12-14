<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Exceptions;

use ProofAge\Sdk\Http\Response;
use ProofAge\Sdk\Http\RetryPolicy;

/**
 * HTTP 429. $retryAfter is the wait the API asked for, in whole seconds, or null when it sent
 * none (or one that is not whole seconds, such as an HTTP date).
 *
 * The SDK waits out a Retry-After at or below the `retry_after_cap` setting and raises this error
 * above it, at once, carrying the wait.
 */
class RateLimitException extends ProofAgeException
{
    public readonly ?int $retryAfter;

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, ?Response $response = null)
    {
        parent::__construct($message, $code, $previous, $response);

        $this->retryAfter = RetryPolicy::retryAfterSeconds($response);
    }
}
