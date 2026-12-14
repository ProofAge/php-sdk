<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Events\ErrorEvent;
use ProofAge\Sdk\Events\RequestEvent;
use ProofAge\Sdk\Events\ResponseEvent;
use ProofAge\Sdk\Exceptions\AuthenticationException;
use ProofAge\Sdk\Exceptions\ExceptionFactory;
use ProofAge\Sdk\Exceptions\NotFoundException;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Exceptions\ValidationException;
use ProofAge\Sdk\Http\Body\FilePart;
use ProofAge\Sdk\Http\Body\MultipartBody;
use ProofAge\Sdk\Http\Body\RawBody;
use ProofAge\Sdk\Http\Curl\CurlHttpClient;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Http\Response;
use ProofAge\Sdk\Signing\Signer;
use ProofAge\Sdk\Testing\FakeHttpClient;
use ProofAge\Sdk\Tests\Support\TimestampedSignature;

class ClientTest extends TestCase
{
    private const CONFIG = [
        'api_key' => 'test-api-key',
        'secret_key' => 'test-secret-key',
        'base_url' => 'https://api.test.com',
        'version' => 'v1',
    ];

    /**
     * @param  array<string, mixed>  $routes
     * @param  array<string, mixed>  $config
     */
    private function client(array $routes, array $config = [], ?FakeHttpClient &$fake = null): Client
    {
        $fake = new FakeHttpClient($routes);

        return new Client(array_merge(self::CONFIG, $config), $fake);
    }

    private function signature(string $canonical, Request $sent): string
    {
        return TimestampedSignature::forRequest($sent, $canonical, 'test-secret-key');
    }

    public function test_it_throws_exception_when_api_key_is_missing(): void
    {
        $this->expectException(ProofAgeException::class);
        $this->expectExceptionMessage('API key is required');

        new Client(['secret_key' => 'test-secret-key', 'base_url' => 'https://api.test.com']);
    }

    public function test_it_throws_exception_when_secret_key_is_missing(): void
    {
        $this->expectException(ProofAgeException::class);
        $this->expectExceptionMessage('Secret key is required');

        new Client(['api_key' => 'test-api-key', 'base_url' => 'https://api.test.com']);
    }

    public function test_base_url_defaults_to_the_production_api(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::json([])]);

        (new Client(['api_key' => 'test-api-key', 'secret_key' => 'test-secret-key'], $fake))->makeRequest('GET', 'workspace');
        (new Client(['api_key' => 'test-api-key', 'secret_key' => 'test-secret-key', 'base_url' => null], $fake))->makeRequest('GET', 'workspace');

        $this->assertSame('https://api.proofage.net/v1/workspace', $fake->sent()[0]->url);
        $this->assertSame('https://api.proofage.net/v1/workspace', $fake->sent()[1]->url);
    }

    public function test_an_explicitly_empty_base_url_is_still_an_error(): void
    {
        $this->expectException(ProofAgeException::class);
        $this->expectExceptionMessage('Base URL is required');

        new Client(['api_key' => 'test-api-key', 'secret_key' => 'test-secret-key', 'base_url' => '']);
    }

    /**
     * The API reference prints `https://api.proofage.net/v1`; passing it must not call `/v1/v1`.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function baseUrlsWithAVersion(): iterable
    {
        yield 'trailing /v1' => ['https://api.test.com/v1', 'v1', 'https://api.test.com/v1/workspace'];
        yield 'trailing /v1/' => ['https://api.test.com/v1/', 'v1', 'https://api.test.com/v1/workspace'];
        yield 'another configured version' => ['https://api.test.com/v2', 'v2', 'https://api.test.com/v2/workspace'];
        yield 'a proxy prefix is kept' => ['https://proxy.test.com/proofage/v1', 'v1', 'https://proxy.test.com/proofage/v1/workspace'];
        yield 'a different version is not touched' => ['https://api.test.com/v1', 'v2', 'https://api.test.com/v1/v2/workspace'];
        yield 'only a whole segment counts' => ['https://api.test.com/apiv1', 'v1', 'https://api.test.com/apiv1/v1/workspace'];
    }

    #[DataProvider('baseUrlsWithAVersion')]
    public function test_a_trailing_version_on_the_base_url_is_not_doubled(string $baseUrl, string $version, string $expectedUrl): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], ['base_url' => $baseUrl, 'version' => $version], $fake);

        $client->makeRequest('GET', 'workspace');

        $sent = $fake->sent()[0];
        $this->assertSame($expectedUrl, $sent->url);
        $this->assertSame('/'.$version.'/workspace', $sent->path);
    }

    public function test_an_empty_string_counts_as_missing(): void
    {
        $this->expectException(ProofAgeException::class);
        $this->expectExceptionMessage('API key is required');

        new Client(['api_key' => '', 'secret_key' => 'test-secret-key', 'base_url' => 'https://api.test.com']);
    }

    public function test_the_default_transport_is_curl_and_an_injected_one_is_returned_as_is(): void
    {
        $this->assertInstanceOf(CurlHttpClient::class, (new Client(self::CONFIG))->transport());

        $fake = new FakeHttpClient;
        $this->assertSame($fake, (new Client(self::CONFIG, $fake))->transport());
    }

    public function test_get_builds_url_path_headers_and_signature_with_no_body(): void
    {
        $client = $this->client(['api.test.com/v1/workspace' => FakeHttpClient::json(['id' => 'ws_1'])], [], $fake);

        $response = $client->makeRequest('GET', 'workspace');

        $this->assertInstanceOf(Response::class, $response);
        $this->assertSame(['id' => 'ws_1'], $response->json());

        $sent = $fake->sent()[0];
        $this->assertSame('GET', $sent->method);
        $this->assertSame('https://api.test.com/v1/workspace', $sent->url);
        $this->assertSame('/v1/workspace', $sent->path);
        $this->assertNull($sent->body);
        $this->assertSame('application/json', $sent->header('Accept'));
        $this->assertNull($sent->header('Content-Type'));
        $this->assertSame('test-api-key', $sent->header('X-API-Key'));
        $this->assertSame($this->signature('GET/v1/workspace', $sent), $sent->header('X-HMAC-Signature'));
        $this->assertSame(30, $sent->timeout);
        $this->assertSame(3, $sent->retryPolicy->maxAttempts);
        $this->assertSame(1000, $sent->retryPolicy->delayMs);
        $this->assertFalse($sent->stream);
        $this->assertNull($sent->sink);
    }

    public function test_base_url_and_endpoint_slashes_and_the_version_are_normalized(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], ['base_url' => 'https://api.test.com/', 'version' => 'v2'], $fake);

        $client->makeRequest('get', '/verifications/ver_1');

        $sent = $fake->sent()[0];
        $this->assertSame('GET', $sent->method);
        $this->assertSame('https://api.test.com/v2/verifications/ver_1', $sent->url);
        $this->assertSame('/v2/verifications/ver_1', $sent->path);
    }

    public function test_version_defaults_to_v1(): void
    {
        $config = self::CONFIG;
        unset($config['version']);
        $fake = new FakeHttpClient(['*' => FakeHttpClient::json([])]);

        (new Client($config, $fake))->makeRequest('GET', 'workspace');

        $this->assertSame('https://api.test.com/v1/workspace', $fake->sent()[0]->url);
    }

    public function test_post_serialises_once_and_signs_the_exact_bytes_it_sends(): void
    {
        // Ported from proofage-laravel-client tests/VerificationResourceTest.php:426-451.
        $client = $this->client(['api.test.com/v1/verifications/ver_123/blocked-face' => FakeHttpClient::raw('', 204)], [], $fake);

        $response = $client->makeRequest('POST', 'verifications/ver_123/blocked-face', ['reason' => 'text here']);

        $this->assertNull($response->json());

        $expectedBody = json_encode(['reason' => 'text here']);
        $sent = $fake->sent()[0];
        $this->assertInstanceOf(RawBody::class, $sent->body);
        $this->assertSame($expectedBody, $sent->body->bytes);
        $this->assertSame('application/json', $sent->header('Content-Type'));
        $this->assertSame($this->signature('POST/v1/verifications/ver_123/blocked-face'.$expectedBody, $sent), $sent->header('X-HMAC-Signature'));
    }

    public function test_default_json_flags_escape_slashes_and_unicode(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        $client->makeRequest('POST', 'verifications', ['callback_url' => 'https://example.com/hook', 'external_metadata' => ['name' => 'Jürgen']]);

        $sent = $fake->sent()[0];
        $this->assertInstanceOf(RawBody::class, $sent->body);
        $this->assertSame('{"callback_url":"https:\/\/example.com\/hook","external_metadata":{"name":"J\u00fcrgen"}}', $sent->body->bytes);
    }

    public function test_empty_data_sends_no_body_and_signs_method_and_path_only(): void
    {
        $client = $this->client(['*' => FakeHttpClient::raw('', 204)], [], $fake);

        $client->makeRequest('POST', 'verifications/ver_123/submit', []);

        $sent = $fake->sent()[0];
        $this->assertNull($sent->body);
        $this->assertNull($sent->header('Content-Type'));
        $this->assertSame($this->signature('POST/v1/verifications/ver_123/submit', $sent), $sent->header('X-HMAC-Signature'));
    }

    public function test_a_body_that_cannot_be_json_encoded_throws_before_anything_is_sent(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        try {
            $client->makeRequest('POST', 'verifications', ['external_metadata' => ['name' => "\xB1\x31"]]);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame('Request body is not JSON-encodable', $e->getMessage());
            $this->assertInstanceOf(\JsonException::class, $e->getPrevious());
        }

        $fake->assertNothingSent();
    }

    /**
     * The signed path must be the path the transport sends. cURL percent-encodes a
     * non-ASCII segment, so signing it raw produced a 401 "HMAC signature is invalid"
     * where the developer should have seen a 404.
     */
    public function test_path_segments_are_percent_encoded_in_both_the_url_and_the_signed_path(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        $client->makeRequest('GET', 'verifications/Jürgen:1+2,x/document');

        $sent = $fake->sent()[0];
        $this->assertSame('https://api.test.com/v1/verifications/J%C3%BCrgen%3A1%2B2%2Cx/document', $sent->url);
        $this->assertSame('/v1/verifications/J%C3%BCrgen%3A1%2B2%2Cx/document', $sent->path);
        $this->assertSame($this->signature('GET/v1/verifications/J%C3%BCrgen%3A1%2B2%2Cx/document', $sent), $sent->header('X-HMAC-Signature'));
    }

    public function test_plain_segments_and_a_query_string_are_unaffected_by_the_encoding(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        $client->makeRequest('GET', '/verifications/0192a3b4-c5d6-7e8f-9a0b-1c2d3e4f5a6b/media/med_1?limit=10');

        $this->assertSame('https://api.test.com/v1/verifications/0192a3b4-c5d6-7e8f-9a0b-1c2d3e4f5a6b/media/med_1?limit=10', $fake->sent()[0]->url);
        $this->assertSame('/v1/verifications/0192a3b4-c5d6-7e8f-9a0b-1c2d3e4f5a6b/media/med_1?limit=10', $fake->sent()[0]->path);
    }

    /** @return iterable<string, array{string}> */
    public static function endpointsTheTransportWouldRewrite(): iterable
    {
        // cURL removes dot segments and strips fragments before sending; whitespace and
        // control characters are rewritten or rejected depending on the transport.
        yield 'parent segment' => ['verifications/../workspace'];
        yield 'current segment' => ['./workspace'];
        yield 'trailing dot segment' => ['verifications/.'];
        yield 'fragment' => ['workspace#frag'];
        yield 'fragment after query' => ['verifications?limit=1#frag'];
        yield 'space' => ['verifications/ver 1'];
        yield 'tab' => ["verifications/ver\t1"];
        yield 'newline' => ["verifications/ver\n1"];
        yield 'nul' => ["verifications/ver\x001"];
        yield 'delete' => ["verifications/ver\x7F1"];
    }

    #[DataProvider('endpointsTheTransportWouldRewrite')]
    public function test_an_endpoint_the_transport_would_rewrite_is_rejected_before_anything_is_sent(string $endpoint): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        try {
            $client->makeRequest('GET', $endpoint);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('endpoint', strtolower($e->getMessage()));
        }

        try {
            $client->makeStreamedRequest('GET', $endpoint);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException) {
        }

        $fake->assertNothingSent();
    }

    public function test_a_query_string_is_normalized_in_the_url_and_the_signed_path(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::json([])]);
        $client = new Client(array_merge(self::CONFIG, ['secret_key' => 'vector-secret-2026']), $fake);

        $client->makeRequest('GET', 'verifications?status=approved&limit=10&q=a+b');

        $sent = $fake->sent()[0];
        $this->assertSame('https://api.test.com/v1/verifications?limit=10&q=a%20b&status=approved', $sent->url);
        $this->assertSame('/v1/verifications?limit=10&q=a%20b&status=approved', $sent->path);
        // The golden vector "query string is normalized" in resources/hmac-vectors.json, timestamped.
        $this->assertSame(TimestampedSignature::forRequest($sent, 'GET/v1/verifications?limit=10&q=a%20b&status=approved', 'vector-secret-2026'), $sent->header('X-HMAC-Signature'));
    }

    public function test_files_make_a_multipart_request_signed_over_fields_and_file_hashes(): void
    {
        $path = sys_get_temp_dir().'/proofage-client-'.uniqid().'.jpg';
        file_put_contents($path, 'not-really-a-jpeg');
        $client = $this->client(['api.test.com/*' => FakeHttpClient::raw('')], [], $fake);

        try {
            $result = $client->makeRequest('POST', 'verifications/ver_123/media', ['type' => 'document', 'side' => 'front'], ['file' => $path]);
        } finally {
            unlink($path);
        }

        $this->assertSame(200, $result->status());
        $this->assertNull($result->json(), 'The upload answers 200 with an empty body.');

        $sent = $fake->sent()[0];
        $this->assertInstanceOf(MultipartBody::class, $sent->body);
        $this->assertSame(['type' => 'document', 'side' => 'front'], $sent->body->fields);
        $this->assertCount(1, $sent->body->files);
        $this->assertSame('file', $sent->body->files[0]->name);
        $this->assertSame(basename($path), $sent->body->files[0]->filename);
        $this->assertSame('not-really-a-jpeg', $sent->body->files[0]->contents);
        $this->assertNull($sent->header('Content-Type'), 'The transport sets the multipart content type with its boundary.');
        $this->assertSame(
            (new Signer('test-secret-key'))->signMultipart('POST', '/v1/verifications/ver_123/media', ['type' => 'document', 'side' => 'front'], [hash('sha256', 'not-really-a-jpeg')], $sent->header('X-Timestamp')),
            $sent->header('X-HMAC-Signature'),
        );
    }

    public function test_files_may_be_paths_spl_file_info_or_file_parts(): void
    {
        $path = sys_get_temp_dir().'/proofage-client-'.uniqid().'.jpg';
        file_put_contents($path, 'bytes');
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        try {
            $client->makeRequest('POST', 'verifications/ver_1/media', ['type' => 'selfie'], [
                'a' => $path,
                'b' => new \SplFileInfo($path),
                'c' => new FilePart('c', 'given.jpg', 'inline'),
            ]);
        } finally {
            unlink($path);
        }

        $sent = $fake->sent()[0];
        $this->assertInstanceOf(MultipartBody::class, $sent->body);
        $this->assertSame(['a', 'b', 'c'], array_map(static fn (FilePart $part): string => $part->name, $sent->body->files));
        $this->assertSame([basename($path), basename($path), 'given.jpg'], array_map(static fn (FilePart $part): string => $part->filename, $sent->body->files));
    }

    public function test_a_missing_file_throws_before_anything_is_sent(): void
    {
        $missing = sys_get_temp_dir().'/proofage-missing-'.uniqid().'.jpg';
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        try {
            $client->makeRequest('POST', 'verifications/ver_1/media', ['type' => 'selfie'], ['file' => $missing]);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame("File not found: {$missing}", $e->getMessage());
        }

        $fake->assertNothingSent();
    }

    public function test_a_multipart_field_name_php_would_rename_throws_before_anything_is_sent(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        try {
            $client->makeRequest('POST', 'verifications/ver_1/media', ['type' => 'selfie', 'device.info' => '{}'], ['file' => new FilePart('file', 'a.jpg', 'x')]);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('device.info', $e->getMessage());
        }

        try {
            $client->makeRequest('POST', 'verifications/ver_1/media', ['type' => 'selfie'], ['a' => new FilePart('file', 'a.jpg', 'x'), 'b' => new FilePart('file', 'b.jpg', 'y')]);
            $this->fail('Expected an InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('"file"', $e->getMessage());
        }

        $fake->assertNothingSent();
    }

    public function test_an_unsupported_file_value_throws(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        $this->expectException(\InvalidArgumentException::class);

        $client->makeRequest('POST', 'verifications/ver_1/media', [], ['file' => 42]);
    }

    public function test_it_throws_authentication_exception_on_401(): void
    {
        $client = $this->client(['api.test.com/*' => FakeHttpClient::json(['error' => ['message' => 'Invalid API key']], 401)]);

        $this->expectException(AuthenticationException::class);
        $this->expectExceptionMessage('Invalid API key');

        $client->makeRequest('GET', 'workspace');
    }

    public function test_it_throws_validation_exception_on_422(): void
    {
        $client = $this->client(['api.test.com/*' => FakeHttpClient::json([
            'error' => ['message' => 'Validation failed'],
            'errors' => ['callback_url' => ['The callback url field is required.']],
        ], 422)]);

        try {
            $client->makeRequest('POST', 'verifications', ['x' => 1]);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('Validation failed', $e->getMessage());
            $this->assertSame(422, $e->getCode());
            $this->assertSame(['callback_url' => ['The callback url field is required.']], $e->getErrors());
        }
    }

    public function test_a_404_throws_the_not_found_exception_with_the_status_as_code(): void
    {
        $client = $this->client(['api.test.com/*' => FakeHttpClient::json(['error' => ['code' => 'MEDIA_NOT_FOUND', 'message' => 'Media not found']], 404)]);

        try {
            $client->makeRequest('GET', 'verifications/ver_1/media/med_1');
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame(NotFoundException::class, $e::class);
            $this->assertSame(404, $e->getCode());
            $this->assertSame('MEDIA_NOT_FOUND', $e->getErrorCode());
            $this->assertSame('Media not found', $e->getMessage());
            $this->assertNotNull($e->getResponse());
            $this->assertSame(404, $e->getResponse()->status());
        }
    }

    public function test_an_injected_exception_factory_decides_what_is_thrown(): void
    {
        $custom = new class('custom') extends ProofAgeException {};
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
        $client = new Client(self::CONFIG, new FakeHttpClient(['*' => FakeHttpClient::json([], 500)]), $factory);

        try {
            $client->makeRequest('GET', 'workspace');
            $this->fail('Expected the custom exception.');
        } catch (ProofAgeException $e) {
            $this->assertSame($custom, $e);
        }
    }

    public function test_streamed_request_without_a_sink_streams_with_the_download_policy(): void
    {
        $client = $this->client(['api.test.com/v1/verifications/ver_1/media/med_1' => FakeHttpClient::raw('binary-image-bytes', 200, ['Content-Type' => 'image/jpeg'])], ['download_retry_attempts' => 2, 'retry_delay' => 5], $fake);

        $response = $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1');

        $this->assertSame('binary-image-bytes', (string) $response->getBody());
        $this->assertSame('image/jpeg', $response->header('content-type'));

        $sent = $fake->sent()[0];
        $this->assertSame('application/json, */*;q=0.8', $sent->header('Accept'));
        $this->assertStringStartsWith('application/json,', (string) $sent->header('Accept'), 'JSON must be the first acceptable type, or the server renders its errors as HTML.');
        $this->assertNull($sent->body);
        $this->assertTrue($sent->stream);
        $this->assertNull($sent->sink);
        $this->assertSame(2, $sent->retryPolicy->maxAttempts);
        $this->assertSame(5, $sent->retryPolicy->delayMs);
        $this->assertSame('test-api-key', $sent->header('X-API-Key'));
        $this->assertSame($this->signature('GET/v1/verifications/ver_1/media/med_1', $sent), $sent->header('X-HMAC-Signature'));
    }

    public function test_streamed_request_with_a_sink_writes_the_file(): void
    {
        $path = sys_get_temp_dir().'/proofage-media-'.uniqid().'.jpg';
        $client = $this->client(['*' => FakeHttpClient::raw('binary-image-bytes')], [], $fake);

        $response = $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1', $path);

        $this->assertSame('binary-image-bytes', file_get_contents($path));
        $this->assertFalse($fake->sent()[0]->stream);

        // The transport writes next to the destination and the file is renamed into place on
        // success, so a failed or interrupted download never leaves a wrong file at $path.
        $partial = $fake->sent()[0]->sink;
        $this->assertIsString($partial);
        $this->assertStringStartsWith($path.'.', $partial);
        $this->assertStringEndsWith('.part', $partial);
        $this->assertSame(dirname($path), dirname($partial));
        $this->assertFileDoesNotExist($partial);
        $this->assertSame($path, $response->getBody()->getMetadata('uri'), 'The returned body streams from the final path.');
        $this->assertSame('binary-image-bytes', (string) $response->getBody());

        unlink($path);
    }

    public function test_a_streamed_request_with_a_sink_that_fails_removes_the_partial_file_and_keeps_the_error_body(): void
    {
        $path = sys_get_temp_dir().'/proofage-media-'.uniqid().'.jpg';
        $client = $this->client(['*' => FakeHttpClient::json(['error' => ['code' => 'MEDIA_NOT_FOUND', 'message' => 'Media not found']], 404)], [], $fake);

        try {
            $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1', $path);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame(404, $e->getCode());
            $this->assertSame('MEDIA_NOT_FOUND', $e->getResponse()?->json('error.code'));
        }

        $this->assertFileDoesNotExist($path);
        $this->assertSame([], glob($path.'*'));
    }

    public function test_streamed_request_maps_errors_the_same_way(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json(['error' => ['code' => 'MEDIA_NOT_FOUND', 'message' => 'Media not found']], 404)]);

        try {
            $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1');
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame(404, $e->getCode());
            $this->assertSame('MEDIA_NOT_FOUND', $e->getErrorCode());
        }
    }

    public function test_download_does_not_retry_a_rate_limit(): void
    {
        // Ported from proofage-laravel-client tests/VerificationResourceTest.php:281-297.
        $client = $this->client(['api.test.com/v1/verifications/ver_1/media/med_1' => [
            FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429),
            FakeHttpClient::raw('bytes'),
        ]], [], $fake);

        try {
            $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1');
            $this->fail('Expected the 429 to surface instead of being retried.');
        } catch (ProofAgeException $exception) {
            $this->assertSame(429, $exception->getCode());
        }

        $fake->assertSentCount(1);
    }

    public function test_interactive_requests_still_retry_a_rate_limit(): void
    {
        // Ported from proofage-laravel-client tests/VerificationResourceTest.php:299-311.
        $client = $this->client(['api.test.com/v1/verifications/ver_1/document' => [
            FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429),
            FakeHttpClient::json(['document' => ['fields' => []], 'media' => [], 'meta' => []]),
        ]], ['retry_delay' => 0], $fake);

        $result = $client->makeRequest('GET', 'verifications/ver_1/document');

        $this->assertIsArray($result->json());
        $this->assertSame(2, $result->attempt());
        $fake->assertSentCount(2);
    }

    public function test_upload_and_submit_are_not_repeated_after_a_server_error_or_a_timeout(): void
    {
        // A 5xx or a timeout does not say the server did nothing: the upload may be stored and
        // the verification submitted. Repeating either would act twice.
        $client = $this->client([
            'api.test.com/v1/verifications/ver_1/submit' => [FakeHttpClient::json(['message' => 'Server Error'], 500), FakeHttpClient::raw('')],
            'api.test.com/v1/verifications' => [FakeHttpClient::timeout(), FakeHttpClient::json(['id' => 'ver_2'], 201)],
        ], ['retry_delay' => 0], $fake);

        try {
            $client->verifications('ver_1')->submit();
            $this->fail('Expected the 500 to surface.');
        } catch (ProofAgeException $e) {
            $this->assertSame(500, $e->getCode());
        }

        try {
            $client->makeRequest('POST', 'verifications', ['external_id' => 'user-1']);
            $this->fail('Expected the timeout to surface.');
        } catch (TransportException $e) {
            $this->assertTrue($e->requestMayHaveBeenSent());
        }

        $fake->assertSentCount(2);
    }

    public function test_a_post_is_retried_when_the_connection_failed_or_the_rate_limiter_said_when(): void
    {
        $client = $this->client(['api.test.com/v1/verifications' => [
            FakeHttpClient::failedConnection(),
            FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT', 'message' => 'Too many requests.']], 429, ['Retry-After' => '1']),
            FakeHttpClient::json(['id' => 'ver_2'], 201),
        ]], ['retry_delay' => 0], $fake);

        $this->assertSame(['id' => 'ver_2'], $client->verifications()->create(['external_id' => 'user-1']));
        $fake->assertSentCount(3);
    }

    public function test_download_retry_attempts_can_be_raised_for_connection_failures(): void
    {
        // Ported from proofage-laravel-client tests/VerificationResourceTest.php:313-343.
        $client = $this->client(['*' => [
            FakeHttpClient::failedConnection('Connection timed out'),
            FakeHttpClient::raw('bytes'),
        ]], ['retry_delay' => 0, 'download_retry_attempts' => 2], $fake);

        $body = $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1')->getBody();

        $this->assertSame('bytes', (string) $body);
        $fake->assertSentCount(2);
    }

    public function test_attempt_counts_are_clamped_to_at_least_one(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], ['retry_attempts' => 0, 'download_retry_attempts' => 0], $fake);

        $client->makeRequest('GET', 'workspace');
        $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1');

        $this->assertSame(1, $fake->sent()[0]->retryPolicy->maxAttempts);
        $this->assertSame(1, $fake->sent()[1]->retryPolicy->maxAttempts);
    }

    /** @return iterable<string, array{string, mixed}> */
    public static function settingsThatAreNotPositiveIntegers(): iterable
    {
        // `timeout => 0.5` became (int) 0, which cURL reads as "no timeout": a caller asking
        // for half a second got forever.
        yield 'timeout float' => ['timeout', 0.5];
        yield 'timeout zero' => ['timeout', 0];
        yield 'timeout negative' => ['timeout', -1];
        yield 'timeout word' => ['timeout', 'abc'];
        yield 'timeout float string' => ['timeout', '0.5'];
        yield 'timeout bool' => ['timeout', true];
        yield 'timeout null' => ['timeout', null];
        yield 'retry_attempts float' => ['retry_attempts', 1.5];
        yield 'retry_attempts negative' => ['retry_attempts', -1];
        yield 'retry_delay float' => ['retry_delay', 1.5];
        yield 'retry_delay negative' => ['retry_delay', -1];
        yield 'download_retry_attempts word' => ['download_retry_attempts', 'x'];
    }

    #[DataProvider('settingsThatAreNotPositiveIntegers')]
    public function test_a_timeout_or_retry_setting_that_is_not_an_integer_is_rejected_at_construction(string $key, mixed $value): void
    {
        try {
            new Client(array_merge(self::CONFIG, [$key => $value]), new FakeHttpClient);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertStringContainsString($key, $e->getMessage());
            $this->assertStringContainsString('integer', $e->getMessage());
        }
    }

    public function test_integer_valued_strings_from_the_environment_are_accepted_as_integers(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], ['timeout' => '7', 'retry_attempts' => '2', 'retry_delay' => '0', 'download_retry_attempts' => '2'], $fake);

        $client->makeRequest('GET', 'workspace');
        $client->makeStreamedRequest('GET', 'verifications/ver_1/media/med_1');

        $this->assertSame(7, $fake->sent()[0]->timeout);
        $this->assertSame(2, $fake->sent()[0]->retryPolicy->maxAttempts);
        $this->assertSame(0, $fake->sent()[0]->retryPolicy->delayMs);
        $this->assertSame(2, $fake->sent()[1]->retryPolicy->maxAttempts);
    }

    public function test_timeout_and_retry_config_reach_the_request(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], ['timeout' => 7, 'retry_attempts' => 5, 'retry_delay' => 250], $fake);

        $client->makeRequest('GET', 'workspace');

        $sent = $fake->sent()[0];
        $this->assertSame(7, $sent->timeout);
        $this->assertSame(5, $sent->retryPolicy->maxAttempts);
        $this->assertSame(250, $sent->retryPolicy->delayMs);
    }

    /**
     * A host framework fakes time by replacing the sleep call (Laravel's Sleep::fake()),
     * which cannot reach a usleep() hard-wired inside the SDK: consumer test suites slept
     * for real, two seconds per retried test at the default delay.
     */
    public function test_an_injected_sleeper_receives_microseconds_and_nothing_sleeps_for_real(): void
    {
        $fake = new FakeHttpClient(['*' => [FakeHttpClient::json([], 429), FakeHttpClient::json([], 503), FakeHttpClient::json(['ok' => true])]]);
        $slept = [];
        $client = new Client(array_merge(self::CONFIG, ['retry_delay' => 1000]), $fake, null, static function (int $microseconds) use (&$slept): void {
            $slept[] = $microseconds;
        });

        $start = hrtime(true);
        $response = $client->makeRequest('GET', 'workspace');

        $this->assertSame(['ok' => true], $response->json());
        $this->assertSame(3, $response->attempt());
        $this->assertSame([1_000_000, 1_000_000], $slept, 'retry_delay is milliseconds; the sleeper gets microseconds, the unit of usleep() and Sleep::usleep().');
        $this->assertLessThan(500, (hrtime(true) - $start) / 1e6, 'With a sleeper injected, the client must not sleep for real.');
    }

    public function test_a_transport_failure_that_survives_every_attempt_is_a_transport_exception(): void
    {
        $client = $this->client(['*' => FakeHttpClient::failedConnection('Connection refused')], ['retry_delay' => 0], $fake);

        try {
            $client->makeRequest('GET', 'workspace');
            $this->fail('Expected a TransportException.');
        } catch (TransportException $e) {
            $this->assertSame('Connection refused', $e->getMessage());
            $this->assertNull($e->getResponse());
        }

        $fake->assertSentCount(3);
    }

    public function test_reused_client_does_not_duplicate_auth_headers_between_requests(): void
    {
        // Ported from proofage-laravel-client tests/VerificationResourceTest.php:453-476.
        $client = $this->client([
            'api.test.com/v1/workspace' => FakeHttpClient::json(['id' => 'ws_123']),
            'api.test.com/v1/verifications/ver_123/blocked-face' => FakeHttpClient::raw('', 204),
        ], [], $fake);

        $client->makeRequest('GET', 'workspace');
        $client->makeRequest('POST', 'verifications/ver_123/blocked-face');

        $blockedFace = $fake->sent()[1];
        $this->assertSame(1, count(array_filter(array_keys($blockedFace->headers), static fn (string $name): bool => strcasecmp($name, 'X-API-Key') === 0)));
        $this->assertSame('test-api-key', $blockedFace->header('X-API-Key'));
        $this->assertSame($this->signature('POST/v1/verifications/ver_123/blocked-face', $blockedFace), $blockedFace->header('X-HMAC-Signature'));
    }

    public function test_middleware_is_pushed_fluently_runs_before_signing_and_can_be_removed(): void
    {
        $client = $this->client(['*' => FakeHttpClient::json([])], [], $fake);

        $returned = $client->pushMiddleware(static fn (Request $request, callable $next): Response => $next($request->withHeader('X-Request-Id', 'req-1')), 'request-id');
        $this->assertSame($client, $returned);

        $client->makeRequest('GET', 'workspace');
        $this->assertSame('req-1', $fake->sent()[0]->header('X-Request-Id'));
        $this->assertSame('test-api-key', $fake->sent()[0]->header('X-API-Key'));

        $this->assertSame($client, $client->removeMiddleware('request-id'));
        $client->makeRequest('GET', 'workspace');
        $this->assertNull($fake->sent()[1]->header('X-Request-Id'));
    }

    public function test_event_listeners_are_registered_fluently_and_fire(): void
    {
        $client = $this->client(['api.test.com/v1/workspace' => FakeHttpClient::json(['id' => 'ws_1']), '*' => FakeHttpClient::failedConnection()], ['retry_attempts' => 1], $fake);
        $log = [];

        $this->assertSame($client, $client->onRequest(static function (RequestEvent $e) use (&$log): void {
            $log[] = ['request', $e->method(), $e->headers()['X-API-Key']];
        }));
        $this->assertSame($client, $client->onResponse(static function (ResponseEvent $e) use (&$log): void {
            $log[] = ['response', $e->status()];
        }));
        $this->assertSame($client, $client->onError(static function (ErrorEvent $e) use (&$log): void {
            $log[] = ['error', $e->exception()->getMessage()];
        }));

        $client->makeRequest('GET', 'workspace');

        try {
            $client->makeRequest('GET', 'consent');
        } catch (TransportException) {
        }

        $this->assertSame([
            ['request', 'GET', '****-key'],
            ['response', 200],
            ['request', 'GET', '****-key'],
            ['error', 'Connection refused'],
        ], $log);
    }

    public function test_client_is_not_final_so_it_can_be_subclassed_and_mocked(): void
    {
        $this->assertFalse((new \ReflectionClass(Client::class))->isFinal());
    }

    public function test_a_download_is_retried_only_when_the_request_never_left(): void
    {
        $fake = new FakeHttpClient(['*' => [FakeHttpClient::failedConnection(), FakeHttpClient::raw('bytes', 200)]]);
        $client = new Client(['api_key' => 'k', 'secret_key' => 's', 'download_retry_attempts' => 3, 'retry_delay' => 0], $fake);

        $this->assertSame('bytes', $client->makeStreamedRequest('GET', 'verifications/v/media/m')->body());
        $fake->assertSentCount(2);
    }

    public function test_a_failure_after_the_request_left_or_mid_body_is_not_retried_even_with_more_attempts(): void
    {
        foreach (['Reading the response body failed: connection reset', 'Operation timed out'] as $message) {
            $fake = new FakeHttpClient(['*' => [
                static function () use ($message): never {
                    throw new TransportException($message, 18);
                },
                FakeHttpClient::raw('bytes', 200),
            ]]);
            $client = new Client(['api_key' => 'k', 'secret_key' => 's', 'download_retry_attempts' => 3, 'retry_delay' => 0], $fake);

            try {
                $client->makeStreamedRequest('GET', 'verifications/v/media/m');
                $this->fail('Expected a TransportException.');
            } catch (TransportException $e) {
                $this->assertSame($message, $e->getMessage());
            }

            $fake->assertSentCount(1);
        }
    }
}
