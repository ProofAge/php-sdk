<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\RateLimitException;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Exceptions\ValidationException;
use ProofAge\Sdk\Testing\FakeHttpClient;

/** Runs errors.json: every case goes through one getVerification call with a single attempt. */
class ErrorsTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function responses(): iterable
    {
        return Fixtures::cases('errors.json', 'error.response');
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function transports(): iterable
    {
        return Fixtures::cases('errors.json', 'error.transport');
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $file
     */
    #[DataProvider('responses')]
    public function test_a_response_becomes_its_error_kind(array $case, array $file): void
    {
        $response = $case['response'];
        $fake = new FakeHttpClient(['*' => FakeHttpClient::raw($response['body'], $response['status'], $response['headers'])]);
        $client = new Client(['api_key' => 'vector-api-key-2026', 'secret_key' => 'vector-secret-2026', 'retry_attempts' => 1], $fake);

        try {
            $client->verifications()->find($file['args']['verification']);
            $this->fail('Expected an error.');
        } catch (ProofAgeException $error) {
            $expect = $case['expect'];

            Fixtures::assertErrorKind($error, $expect['error_kind']);
            $this->assertSame($expect['status'], $error->getCode());
            $this->assertSame($expect['code'], $error->getErrorCode());

            if (array_key_exists('retry_after', $expect)) {
                $this->assertInstanceOf(RateLimitException::class, $error);
                $this->assertSame($expect['retry_after'], $error->retryAfter);
            }

            if (array_key_exists('field_errors', $expect)) {
                $this->assertInstanceOf(ValidationException::class, $error);
                $this->assertSame($expect['field_errors'], $error->getErrors());
            }
        }

        $this->assertCount(1, $fake->sent());
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $file
     */
    #[DataProvider('transports')]
    public function test_a_transport_failure_is_the_network_kind_with_its_cause(array $case, array $file): void
    {
        $cause = new \RuntimeException('socket closed');
        $fake = new FakeHttpClient(['*' => static function () use ($case, $cause): never {
            throw new TransportException('boom', 0, $cause, requestMayHaveBeenSent: $case['transport'] === 'sent');
        }]);
        $client = new Client(['api_key' => 'vector-api-key-2026', 'secret_key' => 'vector-secret-2026', 'retry_attempts' => 1], $fake);

        try {
            $client->verifications()->find($file['args']['verification']);
            $this->fail('Expected an error.');
        } catch (\Throwable $error) {
            Fixtures::assertErrorKind($error, $case['expect']['error_kind']);
            $this->assertSame($cause, $error->getPrevious());
        }
    }
}
