<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Exceptions;

use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Exceptions\AuthenticationException;
use ProofAge\Sdk\Exceptions\BadRequestException;
use ProofAge\Sdk\Exceptions\ConflictException;
use ProofAge\Sdk\Exceptions\DefaultExceptionFactory;
use ProofAge\Sdk\Exceptions\ExceptionFactory;
use ProofAge\Sdk\Exceptions\ExceptionInterface;
use ProofAge\Sdk\Exceptions\NotFoundException;
use ProofAge\Sdk\Exceptions\PaymentRequiredException;
use ProofAge\Sdk\Exceptions\PermissionException;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\RateLimitException;
use ProofAge\Sdk\Exceptions\ServerException;
use ProofAge\Sdk\Exceptions\ValidationException;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;
use ProofAge\Sdk\Http\Response;
use ProofAge\Sdk\Http\RetryPolicy;
use ProofAge\Sdk\Testing\FakeHttpClient;

class ErrorModelTest extends TestCase
{
    public function test_authentication_and_validation_exceptions_extend_the_base(): void
    {
        $this->assertInstanceOf(ProofAgeException::class, new AuthenticationException('x'));
        $this->assertInstanceOf(ProofAgeException::class, new ValidationException('x'));
        $this->assertInstanceOf(ProofAgeException::class, new WebhookVerificationException('CODE', 'x'));
        $this->assertInstanceOf(ExceptionInterface::class, new WebhookVerificationException('CODE', 'x'));
    }

    public function test_from_response_returns_the_subclass_it_is_called_on(): void
    {
        $this->assertInstanceOf(AuthenticationException::class, AuthenticationException::fromResponse(FakeHttpClient::json(['error' => ['message' => 'Unauthorized']], 401)));
        $this->assertInstanceOf(ValidationException::class, ValidationException::fromResponse(FakeHttpClient::json(['error' => ['message' => 'Validation failed'], 'errors' => ['field' => ['required']]], 422)));
    }

    public function test_validation_exception_reads_the_top_level_errors_array(): void
    {
        $exception = ValidationException::fromResponse(FakeHttpClient::json([
            'error' => ['message' => 'Validation failed'],
            'errors' => ['callback_url' => ['The callback url field is required.']],
        ], 422));

        $this->assertSame('Validation failed', $exception->getMessage());
        $this->assertSame(422, $exception->getCode());
        $this->assertSame(['callback_url' => ['The callback url field is required.']], $exception->getErrors());
        $this->assertSame([], ValidationException::fromResponse(FakeHttpClient::json(['error' => ['message' => 'x']], 422))->getErrors());
        $this->assertSame([], (new ValidationException('no response'))->getErrors());
    }

    public function test_webhook_verification_exception_carries_code_status_and_the_rendered_body_shape(): void
    {
        $exception = new WebhookVerificationException('INVALID_SIGNATURE', 'HMAC signature is invalid');

        $this->assertSame('INVALID_SIGNATURE', $exception->errorCode);
        $this->assertSame(401, $exception->statusCode);
        $this->assertSame(401, $exception->getCode());
        $this->assertSame('HMAC signature is invalid', $exception->getMessage());
        $this->assertNull($exception->getResponse());
        $this->assertSame(['error' => ['code' => 'INVALID_SIGNATURE', 'message' => 'HMAC signature is invalid']], $exception->toArray());

        $teapot = new WebhookVerificationException('CONFIGURATION_ERROR', 'Middleware configuration is incomplete', 418);
        $this->assertSame(418, $teapot->statusCode);
        $this->assertSame(418, $teapot->getCode());
    }

    public function test_the_default_factory_maps_401_and_422(): void
    {
        $factory = new DefaultExceptionFactory;
        $this->assertInstanceOf(ExceptionFactory::class, $factory);

        $unauthorized = $factory->fromResponse(FakeHttpClient::json(['error' => ['message' => 'Invalid API key']], 401));
        $this->assertInstanceOf(AuthenticationException::class, $unauthorized);
        $this->assertSame('Invalid API key', $unauthorized->getMessage());

        $invalid = $factory->fromResponse(FakeHttpClient::json(['errors' => ['x' => ['y']]], 422));
        $this->assertInstanceOf(ValidationException::class, $invalid);
        $this->assertSame(['x' => ['y']], $invalid->getErrors());
    }

    public function test_the_default_factory_maps_each_status_to_its_kind(): void
    {
        $factory = new DefaultExceptionFactory;
        $expected = [
            400 => BadRequestException::class,
            401 => AuthenticationException::class,
            402 => PaymentRequiredException::class,
            403 => PermissionException::class,
            404 => NotFoundException::class,
            409 => ConflictException::class,
            422 => ValidationException::class,
            429 => RateLimitException::class,
            500 => ServerException::class,
            503 => ServerException::class,
            599 => ServerException::class,
            408 => ProofAgeException::class,
            418 => ProofAgeException::class,
            600 => ProofAgeException::class,
        ];

        foreach ($expected as $status => $class) {
            $error = $factory->fromResponse(FakeHttpClient::json(['error' => ['code' => 'C', 'message' => 'm']], $status));

            $this->assertSame($class, $error::class, (string) $status);
            $this->assertInstanceOf(ProofAgeException::class, $error);
            $this->assertSame($status, $error->getCode());
            $this->assertSame('C', $error->getErrorCode());
        }
    }

    public function test_retry_after_is_whole_seconds_or_null(): void
    {
        foreach (['17' => 17, '0' => 0, ' 5 ' => 5, '' => null, '1.5' => null, '-1' => null, 'Wed, 21 Oct 2026 07:28:00 GMT' => null, '99999999999999999999' => null, '1234567890' => null] as $header => $seconds) {
            $response = FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429, ['Retry-After' => (string) $header]);

            $this->assertSame($seconds, RetryPolicy::retryAfterSeconds($response), "Retry-After: {$header}");
            $this->assertSame($seconds, RateLimitException::fromResponse($response)->retryAfter);
        }

        $this->assertNull(RetryPolicy::retryAfterSeconds(FakeHttpClient::json([], 429)));
        $this->assertNull(RetryPolicy::retryAfterSeconds(null));
        $this->assertNull(RateLimitException::fromResponse(FakeHttpClient::json([], 429))->retryAfter);
        $this->assertSame(999999999, RetryPolicy::retryAfterSeconds(FakeHttpClient::json([], 429, ['retry-after' => '999999999'])));
    }

    public function test_a_custom_factory_can_substitute_its_own_classes(): void
    {
        $custom = new class extends ProofAgeException {};
        $factory = new class($custom) implements ExceptionFactory
        {
            public function __construct(private ProofAgeException $exception) {}

            public function fromResponse(Response $response): ProofAgeException
            {
                return $this->exception;
            }

            public function configuration(string $message, ?\Throwable $previous = null): ProofAgeException
            {
                return $this->exception;
            }
        };

        $this->assertSame($custom, $factory->fromResponse(FakeHttpClient::json([], 500)));
    }
}
