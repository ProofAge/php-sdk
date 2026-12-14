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
 * above it, at once, carrying the wait. A 429 REAUTH_RATE_LIMITED clears over 24 hours: it is raised at
 * once on every method and $retryAfter is null whatever headers came with it.
 */
class RateLimitException extends ProofAgeException
{
    public readonly ?int $retryAfter;

    public function __construct(string $message = '', int $code = 0, ?\Throwable $previous = null, ?Response $response = null)
    {
        parent::__construct($message, $code, $previous, $response);

        $this->retryAfter = $this->getErrorCode() === RetryPolicy::NOT_RETRIED_429_CODE ? null : RetryPolicy::retryAfterSeconds($response);
    }
}
