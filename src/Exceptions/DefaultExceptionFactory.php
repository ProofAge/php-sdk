<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Exceptions;

use ProofAge\Sdk\Http\Response;

/** One class per kind: 400, 401, 402, 403, 404, 409, 422, 429 and 5xx. Any other status is the base class. */
final class DefaultExceptionFactory implements ExceptionFactory
{
    public function fromResponse(Response $response): ProofAgeException
    {
        $status = $response->status();

        return match (true) {
            $status === 400 => BadRequestException::fromResponse($response),
            $status === 401 => AuthenticationException::fromResponse($response),
            $status === 402 => PaymentRequiredException::fromResponse($response),
            $status === 403 => PermissionException::fromResponse($response),
            $status === 404 => NotFoundException::fromResponse($response),
            $status === 409 => ConflictException::fromResponse($response),
            $status === 422 => ValidationException::fromResponse($response),
            $status === 429 => RateLimitException::fromResponse($response),
            $status >= 500 && $status <= 599 => ServerException::fromResponse($response),
            default => ProofAgeException::fromResponse($response),
        };
    }

    public function configuration(string $message, ?\Throwable $previous = null): ProofAgeException
    {
        return new ProofAgeException($message, 0, $previous);
    }
}
