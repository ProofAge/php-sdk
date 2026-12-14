<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\RateLimitException;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Exceptions\ValidationException;
use ProofAge\Sdk\Testing\FakeHttpClient;
use ProofAge\Sdk\Tests\Support\EchoServer;

/**
 * Runs errors.json: every case goes through one getVerification call with a single attempt.
 *
 * Limitation: the `error.transport` fixture cases themselves use a fake transport that throws the SDK's own
 * TransportException, so they prove the mapping and the cause only; the two real-transport tests below cover
 * the bundled cURL transport.
 */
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
        Fixtures::executed($case['kind']);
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
        Fixtures::executed($case['kind']);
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

    /**
     * The fixture cases above use a fake transport, which proves only the mapping. These two drive the real
     * bundled cURL transport, so a raw exception or a bare cURL failure escaping would fail them.
     */
    #[Group('network-local')]
    public function test_a_refused_connection_on_the_bundled_transport_is_the_network_kind(): void
    {
        $client = new Client(['api_key' => 'k', 'secret_key' => 's', 'base_url' => 'http://127.0.0.1:'.EchoServer::freePort(), 'retry_attempts' => 1, 'timeout' => 2]);

        try {
            $client->verifications()->find('ver_1');
            $this->fail('Expected a TransportException.');
        } catch (\Throwable $error) {
            Fixtures::assertErrorKind($error, 'network');
            $this->assertInstanceOf(TransportException::class, $error);
            $this->assertFalse($error->requestMayHaveBeenSent(), 'nothing left');
            $this->assertSame(CURLE_COULDNT_CONNECT, $error->getCode(), 'the cURL errno is the cause of the bundled transport');
        }
    }

    #[Group('network-local')]
    public function test_a_timeout_on_the_bundled_transport_is_the_network_kind(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, (string) $errstr);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);

        try {
            $client = new Client(['api_key' => 'k', 'secret_key' => 's', 'base_url' => "http://127.0.0.1:{$port}", 'retry_attempts' => 1, 'timeout' => 1]);

            $client->verifications()->find('ver_1');
            $this->fail('Expected a TransportException.');
        } catch (\Throwable $error) {
            Fixtures::assertErrorKind($error, 'network');
            $this->assertInstanceOf(TransportException::class, $error);
            $this->assertTrue($error->requestMayHaveBeenSent(), 'the connection was made, so the server may have the request');
            $this->assertSame(CURLE_OPERATION_TIMEDOUT, $error->getCode());
        } finally {
            fclose($server);
        }
    }

    public static function tearDownAfterClass(): void
    {
        Fixtures::assertExecuted('error.response', 'error.transport');

        parent::tearDownAfterClass();
    }
}
