<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Resources;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Enums\ErasureReasonCode;
use ProofAge\Sdk\Enums\VerificationStatus;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Exceptions\ValidationException;
use ProofAge\Sdk\Http\Body\FilePart;
use ProofAge\Sdk\Http\Body\MultipartBody;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Resources\VerificationResource;
use ProofAge\Sdk\Testing\FakeHttpClient;
use ProofAge\Sdk\Tests\Support\TimestampedSignature;
use Psr\Http\Message\StreamInterface;

/**
 * Ported from proofage-laravel-client tests/VerificationResourceTest.php with Http::fake()
 * replaced by FakeHttpClient; assertions unchanged. The retry cases (:281-343) live in
 * ClientTest and RetryMiddlewareTest.
 */
class VerificationResourceTest extends TestCase
{
    private FakeHttpClient $fake;

    private string $imagePath;

    protected function setUp(): void
    {
        $this->imagePath = sys_get_temp_dir().'/proofage-resource-'.uniqid().'.jpg';
        file_put_contents($this->imagePath, 'not-really-a-jpeg');
    }

    protected function tearDown(): void
    {
        @unlink($this->imagePath);
    }

    /**
     * A verification as the API renders it (VerificationResource), before anything happened.
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private static function verification(string $id, string $status, array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'external_id' => 'user-42',
            'external_metadata' => null,
            'redirect_url' => 'https://example.com/done',
            'status' => $status,
            'reason' => null,
            'duplicate_check' => ['checked' => false, 'duplicate_count' => 0, 'duplicates' => []],
            'erasure' => null,
            'consent_accepted_at' => null,
            'created_at' => '2026-09-27T10:00:00+00:00',
            'updated_at' => '2026-09-27T10:00:00+00:00',
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $fakeResponses
     * @param  array<string, mixed>  $config
     */
    private function makeFakedClient(array $fakeResponses, array $config = []): Client
    {
        $this->fake = new FakeHttpClient($fakeResponses);

        return new Client(array_merge([
            'api_key' => 'test-api-key',
            'secret_key' => 'test-secret-key',
            'base_url' => 'https://api.test.com',
            'version' => 'v1',
        ], $config), $this->fake);
    }

    public function test_verifications_returns_a_resource_with_or_without_an_id(): void
    {
        $client = $this->makeFakedClient([]);

        $this->assertInstanceOf(VerificationResource::class, $client->verifications());
        $this->assertInstanceOf(VerificationResource::class, $client->verifications('ver_1'));
        $this->assertSame(0, VerificationResource::GENDER_FEMALE);
        $this->assertSame(1, VerificationResource::GENDER_MALE);
    }

    public function test_create_sends_post_with_data(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications' => FakeHttpClient::json(self::verification('ver_new', 'created', [
                'redirect_url' => 'https://example.com/callback',
                'url' => 'https://idv.proofage.net/v/eyJ0',
            ]), 201),
        ]);

        $result = $client->verifications()->create([
            'callback_url' => 'https://example.com/callback',
            'external_id' => 'user-42',
            'metadata' => ['user_id' => 42],
            'page_url' => 'https://example.com/signup',
        ]);

        $this->assertEquals('ver_new', $result['id']);
        $this->assertEquals('created', $result['status']);
        $this->assertSame('https://idv.proofage.net/v/eyJ0', $result['url']);
        $this->assertSame('https://example.com/callback', $result['redirect_url']);
        $this->assertSame(['checked' => false, 'duplicate_count' => 0, 'duplicates' => []], $result['duplicate_check']);
        $this->assertNull($result['erasure']);
        $this->assertSame('https://example.com/signup', json_decode((string) $this->fake->sent()[0]->body?->bytes, true)['page_url']);

        $this->fake->assertSent(function (Request $request) {
            return $request->method === 'POST'
                && str_contains($request->url, '/v1/verifications')
                && $request->header('X-HMAC-Signature') !== null;
        });
    }

    public function test_create_sends_the_reference_of_a_face_re_verification_and_returns_its_reauth_block(): void
    {
        $reauth = ['reference_verification_id' => 'ver_kyc', 'reference_verified_at' => '2026-05-02T10:14:00+00:00'];
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications' => FakeHttpClient::json(self::verification('ver_re', 'created', [
                'reauth' => $reauth,
                'url' => 'https://idv.proofage.net/q/AB12cd34Ef',
            ]), 201),
        ]);

        $result = $client->verifications()->create(['external_id' => 'student-42', 'reference_verification_id' => 'ver_kyc']);

        $this->assertSame($reauth, $result['reauth']);
        $this->assertSame(
            ['external_id' => 'student-42', 'reference_verification_id' => 'ver_kyc'],
            json_decode((string) $this->fake->sent()[0]->body?->bytes, true),
        );
        $this->assertNotNull($this->fake->sent()[0]->header('X-HMAC-Signature'));
    }

    /**
     * @return array<string, array{0: int, 1: string, 2: class-string<ProofAgeException>}>
     */
    public static function reauthRefusals(): array
    {
        return [
            'not found' => [404, 'REFERENCE_VERIFICATION_NOT_FOUND', ProofAgeException::class],
            'not approved' => [422, 'REFERENCE_NOT_APPROVED', ValidationException::class],
            'not supported' => [422, 'REFERENCE_NOT_SUPPORTED', ValidationException::class],
            'unavailable' => [422, 'REFERENCE_UNAVAILABLE', ValidationException::class],
            'rate limited' => [429, 'REAUTH_RATE_LIMITED', ProofAgeException::class],
        ];
    }

    /**
     * @param  class-string<ProofAgeException>  $exception
     */
    #[DataProvider('reauthRefusals')]
    public function test_a_refused_face_re_verification_throws_with_its_code(int $status, string $code, string $exception): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications' => FakeHttpClient::json(['error' => ['code' => $code, 'message' => 'Refused.']], $status),
        ]);

        try {
            $client->verifications()->create(['reference_verification_id' => 'ver_kyc']);
            $this->fail('Expected an exception.');
        } catch (ProofAgeException $e) {
            $this->assertInstanceOf($exception, $e);
            $this->assertSame($status, $e->getCode());
            $this->assertSame($code, $e->getErrorCode());
        }

        $this->assertCount(1, $this->fake->sent(), 'A refusal is not retried, REAUTH_RATE_LIMITED included.');
    }

    public function test_find_sends_get_to_correct_endpoint(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_abc' => FakeHttpClient::json(self::verification('ver_abc', 'approved', [
                'consent_accepted_at' => '2026-09-27T10:01:00+00:00',
                'duplicate_check' => ['checked' => true, 'duplicate_count' => 1, 'duplicates' => [
                    ['verification_id' => 'ver_old', 'external_id' => 'user-7', 'similarity_score' => 0.91, 'verified_at' => '2026-08-01T09:00:00+00:00'],
                ]],
                'erasure' => ['erased_at' => '2026-09-27T12:00:00+00:00', 'scope' => 'personal_data', 'reason' => 'data_subject_request', 'requested_via' => 'api'],
            ])),
        ]);

        $result = $client->verifications()->find('ver_abc');

        $this->assertEquals('ver_abc', $result['id']);
        $this->assertEquals('approved', $result['status']);
        $this->assertSame(1, $result['duplicate_check']['duplicate_count']);
        $this->assertSame('ver_old', $result['duplicate_check']['duplicates'][0]['verification_id']);
        $this->assertSame('personal_data', $result['erasure']['scope']);
        $this->assertArrayNotHasKey('url', $result);

        $this->fake->assertSent(function (Request $request) {
            return $request->method === 'GET'
                && str_contains($request->url, '/v1/verifications/ver_abc');
        });
    }

    public function test_get_throws_when_no_id_set(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Verification ID is required');

        $client->verifications()->get();
    }

    public function test_get_fetches_by_constructor_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_xyz' => FakeHttpClient::json(self::verification('ver_xyz', 'documents_required')),
        ]);

        $result = $client->verifications('ver_xyz')->get();

        $this->assertEquals('ver_xyz', $result['id']);
        $this->assertSame(VerificationStatus::DOCUMENTS_REQUIRED, VerificationStatus::tryFrom($result['status']));
    }

    public function test_accept_consent_sends_post(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/consent' => FakeHttpClient::json(['consent_version_id' => 1, 'consent_accepted_at' => '2026-09-27T10:01:00+00:00']),
        ]);

        $result = $client->verifications('ver_123')->acceptConsent([
            'consent_version_id' => 1,
            'text_sha256' => str_repeat('ab', 32),
            'in_iframe' => false,
        ]);

        $this->assertSame(['consent_version_id' => 1, 'consent_accepted_at' => '2026-09-27T10:01:00+00:00'], $result);

        $this->fake->assertSent(function (Request $request) {
            return $request->method === 'POST'
                && str_contains($request->url, '/v1/verifications/ver_123/consent');
        });
    }

    public function test_accept_consent_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);

        $client->verifications()->acceptConsent(['consent_version_id' => 1]);
    }

    public function test_upload_media_sends_multipart_request(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::raw(''),
        ]);

        $result = $client->verifications('ver_123')->uploadMedia([
            'type' => 'document',
            'side' => 'front',
            'document' => 'passport',
            'file' => $this->imagePath,
        ]);

        $this->assertNull($result, 'The API answers 200 with an empty body.');

        $this->fake->assertSent(function (Request $request) {
            return str_contains($request->url, '/v1/verifications/ver_123/media')
                && $request->header('X-HMAC-Signature') !== null;
        });

        $sent = $this->fake->sent()[0];
        $this->assertInstanceOf(MultipartBody::class, $sent->body);
        $this->assertSame(['type' => 'document', 'side' => 'front', 'document' => 'passport'], $sent->body->fields, '`file` is extracted from the data into the multipart files.');
        $this->assertSame('file', $sent->body->files[0]->name);
        $this->assertSame(basename($this->imagePath), $sent->body->files[0]->filename);
    }

    public function test_upload_media_accepts_an_uploaded_file_shaped_object(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::raw(''),
        ]);
        $uploaded = new class($this->imagePath) extends \SplFileInfo
        {
            public function getClientOriginalName(): string
            {
                return 'selfie.jpg';
            }
        };

        $client->verifications('ver_123')->uploadMedia(['type' => 'selfie', 'file' => $uploaded]);

        $sent = $this->fake->sent()[0];
        $this->assertInstanceOf(MultipartBody::class, $sent->body);
        $this->assertSame('selfie.jpg', $sent->body->files[0]->filename);
        $this->assertSame('not-really-a-jpeg', $sent->body->files[0]->contents);
    }

    public function test_upload_media_accepts_a_file_part(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::raw(''),
        ]);

        $client->verifications('ver_123')->uploadMedia(['type' => 'selfie', 'file' => new FilePart('file', 'inline.jpg', 'bytes')]);

        $sent = $this->fake->sent()[0];
        $this->assertInstanceOf(MultipartBody::class, $sent->body);
        $this->assertSame('inline.jpg', $sent->body->files[0]->filename);
    }

    public function test_upload_media_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);

        $client->verifications()->uploadMedia(['type' => 'selfie']);
    }

    public function test_upload_media_without_a_file_sends_json(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::raw(''),
        ]);

        $client->verifications('ver_123')->uploadMedia(['type' => 'selfie']);

        $this->assertNotInstanceOf(MultipartBody::class, $this->fake->sent()[0]->body);
    }

    public function test_submit_sends_post(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/submit' => FakeHttpClient::raw(''),
        ]);

        $result = $client->verifications('ver_123')->submit();

        $this->assertNull($result, 'The API answers 200 with an empty body.');

        $this->fake->assertSent(function (Request $request) {
            return $request->method === 'POST'
                && str_contains($request->url, '/v1/verifications/ver_123/submit');
        });
    }

    public function test_an_upload_quality_failure_is_a_validation_exception_carrying_its_code(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json(['code' => 'FACE_NOT_FOUND', 'message' => 'Face validation failed. Please upload a clear, well-lit selfie with your face fully visible.'], 422),
        ]);

        try {
            $client->verifications('ver_123')->uploadMedia(['type' => 'selfie', 'file' => $this->imagePath]);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('FACE_NOT_FOUND', $e->getErrorCode());
            $this->assertStringStartsWith('Face validation failed.', $e->getMessage());
        }
    }

    public function test_a_submit_refused_for_missing_media_is_a_validation_exception_carrying_its_code(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json(['error' => ['code' => 'MISSING_REQUIRED_MEDIA', 'message' => 'All required media must be uploaded before submitting.']], 422),
        ]);

        try {
            $client->verifications('ver_123')->submit();
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('MISSING_REQUIRED_MEDIA', $e->getErrorCode());
        }
    }

    public function test_submit_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);

        $client->verifications()->submit();
    }

    public function test_document_sends_get_to_document_endpoint(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/document' => FakeHttpClient::json([
                'document' => [
                    'fields' => [
                        'first_name' => 'John',
                        'last_name' => 'Doe',
                        'date_of_birth' => '1990-01-15',
                        'document_number' => 'AB123456',
                    ],
                ],
                'media' => [
                    [
                        'id' => 'media_selfie',
                        'type' => 'selfie',
                        'url' => 'https://api.test.com/v1/verifications/ver_123/media/media_selfie',
                    ],
                ],
                'meta' => [
                    'attempt_id' => 'attempt_123',
                ],
            ]),
        ]);

        $result = $client->verifications('ver_123')->document();

        $this->assertSame('John', $result['document']['fields']['first_name']);
        $this->assertSame('AB123456', $result['document']['fields']['document_number']);
        $this->assertSame('attempt_123', $result['meta']['attempt_id']);

        $this->fake->assertSent(function (Request $request) {
            return $request->method === 'GET'
                && str_contains($request->url, '/v1/verifications/ver_123/document')
                && $request->header('X-HMAC-Signature') !== null;
        });
    }

    public function test_document_returns_the_kyc_object_with_an_unknown_type(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/document' => FakeHttpClient::json([
                'document' => [
                    'type' => 'health_card',
                    'issuing_country' => 'DE',
                    'issuing_subdivision' => null,
                    'fields' => [
                        'first_name' => 'JANE',
                        'middle_name' => null,
                        'last_name' => 'DOE',
                        'date_of_birth' => '1990-04-12',
                        'gender' => 'F',
                        'nationality' => 'DE',
                        'place_of_birth' => 'BERLIN',
                        'address' => "Rua das Flores 12\n1000-001 LISBOA",
                        'document_number' => 'X1234567',
                        'issue_date' => '2020-04-14',
                        'expiry_date' => '2030-04-30',
                    ],
                ],
                'media' => [],
                'meta' => ['attempt_id' => 'attempt_123'],
            ]),
        ]);

        $result = $client->verifications('ver_123')->document();

        $this->assertSame('health_card', $result['document']['type']);
        $this->assertSame('DE', $result['document']['issuing_country']);
        $this->assertNull($result['document']['issuing_subdivision']);
        $this->assertCount(11, $result['document']['fields']);
        $this->assertSame("Rua das Flores 12\n1000-001 LISBOA", $result['document']['fields']['address']);
        $this->assertSame('2030-04-30', $result['document']['fields']['expiry_date']);
    }

    public function test_document_returns_the_reduced_object_on_an_age_workspace(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/document' => FakeHttpClient::json([
                'document' => [
                    'type' => 'driver_license',
                    'issuing_country' => 'US',
                    'issuing_subdivision' => 'CA',
                    'fields' => [
                        'first_name' => 'JEAN',
                        'last_name' => 'MARTIN',
                        'date_of_birth' => null,
                        'document_number' => 'X4RTBPFW4',
                    ],
                ],
                'media' => [],
                'meta' => ['attempt_id' => null],
            ]),
        ]);

        $result = $client->verifications('ver_123')->document();

        $this->assertSame('driver_license', $result['document']['type']);
        $this->assertSame('CA', $result['document']['issuing_subdivision']);
        $this->assertNull($result['document']['fields']['date_of_birth']);
        $this->assertArrayNotHasKey('gender', $result['document']['fields']);
        $this->assertArrayNotHasKey('address', $result['document']['fields']);
        $this->assertArrayNotHasKey('expiry_date', $result['document']['fields']);
    }

    public function test_download_media_streams_bytes_from_the_media_endpoint(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_1/media/med_1' => FakeHttpClient::raw(
                'binary-image-bytes',
                200,
                ['Content-Type' => 'image/jpeg'],
            ),
        ]);

        $body = $client->verifications('ver_1')->downloadMedia('med_1');

        $this->assertInstanceOf(StreamInterface::class, $body);
        $this->assertSame('binary-image-bytes', (string) $body);

        $this->fake->assertSent(function (Request $request) {
            return $request->method === 'GET'
                && str_contains($request->url, '/v1/verifications/ver_1/media/med_1')
                && $request->header('X-API-Key') !== null
                && $request->header('X-HMAC-Signature') !== null
                && $request->stream === true;
        });
    }

    public function test_download_media_can_be_called_twice_against_the_same_fake_route(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_1/media/*' => FakeHttpClient::raw('binary-image-bytes'),
        ]);

        $first = $client->verifications('ver_1')->downloadMedia('med_1')->getContents();
        $second = $client->verifications('ver_1')->downloadMedia('med_2')->getContents();

        $this->assertSame('binary-image-bytes', $first);
        $this->assertSame('binary-image-bytes', $second, 'A second download in a consumer test used to come back empty.');
    }

    public function test_download_media_signs_the_path_with_an_empty_body(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_1/media/med_1' => FakeHttpClient::raw('bytes'),
        ]);

        $client->verifications('ver_1')->downloadMedia('med_1');

        $this->fake->assertSent(fn (Request $request) => $request->header('X-HMAC-Signature') === TimestampedSignature::forRequest($request, 'GET/v1/verifications/ver_1/media/med_1', 'test-secret-key'));
    }

    public function test_download_media_to_writes_the_file_to_disk(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_1/media/med_1' => FakeHttpClient::raw('binary-image-bytes'),
        ]);

        $path = sys_get_temp_dir().'/proofage-media-'.uniqid().'.jpg';

        $returned = $client->verifications('ver_1')->downloadMediaTo('med_1', $path);

        $this->assertSame($path, $returned);
        $this->assertFileExists($path);
        $this->assertSame('binary-image-bytes', file_get_contents($path));

        unlink($path);
    }

    /**
     * On a 404 the destination used to hold the JSON error body under the media's
     * filename, and on a transport failure an empty file: a caller who did not check had
     * a corrupt "media" file on disk.
     */
    public function test_download_media_to_leaves_no_file_when_the_server_answers_an_error(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_1/media/med_1' => FakeHttpClient::json(['error' => ['code' => 'MEDIA_NOT_FOUND', 'message' => 'Media not found']], 404),
        ]);
        $path = sys_get_temp_dir().'/proofage-media-'.uniqid().'.jpg';

        try {
            $client->verifications('ver_1')->downloadMediaTo('med_1', $path);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame(404, $e->getCode());
            $this->assertSame('MEDIA_NOT_FOUND', $e->getErrorCode(), 'The error body is still readable from the exception.');
            $this->assertSame('Media not found', $e->getMessage());
        }

        $this->assertFileDoesNotExist($path);
        $this->assertSame([], glob($path.'*'), 'No partial file is left next to the destination.');
    }

    public function test_download_media_to_leaves_no_file_when_the_transport_fails(): void
    {
        $client = $this->makeFakedClient(['*' => FakeHttpClient::failedConnection('Connection timed out')]);
        $path = sys_get_temp_dir().'/proofage-media-'.uniqid().'.jpg';

        try {
            $client->verifications('ver_1')->downloadMediaTo('med_1', $path);
            $this->fail('Expected a TransportException.');
        } catch (TransportException $e) {
            $this->assertSame('Connection timed out', $e->getMessage());
        }

        $this->assertFileDoesNotExist($path);
        $this->assertSame([], glob($path.'*'));
    }

    public function test_download_media_to_keeps_an_existing_file_intact_when_the_download_fails(): void
    {
        $client = $this->makeFakedClient(['*' => FakeHttpClient::json(['error' => ['code' => 'MEDIA_NOT_FOUND']], 404)]);
        $path = sys_get_temp_dir().'/proofage-media-'.uniqid().'.jpg';
        file_put_contents($path, 'previous-download');

        try {
            $client->verifications('ver_1')->downloadMediaTo('med_1', $path);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException) {
        }

        $this->assertSame('previous-download', file_get_contents($path));
        $this->assertSame([$path], glob($path.'*'));

        unlink($path);
    }

    public function test_download_media_to_replaces_an_existing_file_on_success(): void
    {
        $client = $this->makeFakedClient(['*' => FakeHttpClient::raw('fresh-bytes')]);
        $path = sys_get_temp_dir().'/proofage-media-'.uniqid().'.jpg';
        file_put_contents($path, 'stale-bytes');

        $client->verifications('ver_1')->downloadMediaTo('med_1', $path);

        $this->assertSame('fresh-bytes', file_get_contents($path));
        $this->assertSame([$path], glob($path.'*'));

        unlink($path);
    }

    public function test_download_media_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([]);

        $this->expectException(\InvalidArgumentException::class);

        $client->verifications()->downloadMedia('med_1');
    }

    public function test_download_media_to_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([]);

        $this->expectException(\InvalidArgumentException::class);

        $client->verifications()->downloadMediaTo('med_1', sys_get_temp_dir().'/never-written.jpg');
    }

    public function test_document_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Verification ID is required');

        $client->verifications()->document();
    }

    public function test_estimation_sends_get_to_estimation_endpoint(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/estimation' => FakeHttpClient::json([
                'verification_id' => 'ver_123',
                'attempt_id' => 'attempt_123',
                'age_threshold' => [
                    'minimum' => 18,
                    'passed' => true,
                    'confidence' => 0.98,
                ],
                'gender' => [
                    'value' => 0,
                    'confidence' => 0.93,
                ],
            ]),
        ]);

        $result = $client->verifications('ver_123')->estimation();

        $this->assertSame('ver_123', $result['verification_id']);
        $this->assertSame(18, $result['age_threshold']['minimum']);
        $this->assertSame(VerificationResource::GENDER_FEMALE, $result['gender']['value']);

        $this->fake->assertSent(function (Request $request) {
            return $request->method === 'GET'
                && str_contains($request->url, '/v1/verifications/ver_123/estimation')
                && $request->header('X-HMAC-Signature') !== null;
        });
    }

    public function test_estimation_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Verification ID is required');

        $client->verifications()->estimation();
    }

    public function test_block_face_sends_post(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/blocked-face' => FakeHttpClient::raw('', 204),
        ]);

        $result = $client->verifications('ver_123')->blockFace();

        $this->assertNull($result);

        $this->fake->assertSent(function (Request $request) {
            return $request->method === 'POST'
                && str_contains($request->url, '/v1/verifications/ver_123/blocked-face')
                && $request->header('X-HMAC-Signature') !== null
                && $request->body === null;
        });
    }

    public function test_block_face_sends_optional_body_data(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/blocked-face' => FakeHttpClient::raw('', 204),
        ]);

        $result = $client->verifications('ver_123')->blockFace([
            'reason' => 'text here',
        ]);

        $this->assertNull($result);

        $expectedBody = json_encode(['reason' => 'text here']);
        $this->fake->assertSent(function (Request $request) use ($expectedBody) {
            return $request->method === 'POST'
                && str_contains($request->url, '/v1/verifications/ver_123/blocked-face')
                && $request->body?->bytes === $expectedBody
                && $request->header('X-HMAC-Signature') === TimestampedSignature::forRequest($request, 'POST/v1/verifications/ver_123/blocked-face'.$expectedBody, 'test-secret-key');
        });
    }

    public function test_block_face_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Verification ID is required');

        $client->verifications()->blockFace();
    }

    public function test_erase_personal_data_sends_a_signed_delete_and_returns_the_erased_verification(): void
    {
        $erasure = [
            'erased_at' => '2026-11-06T12:00:00+00:00',
            'scope' => 'personal_data',
            'reason' => 'customer_request',
            'requested_via' => 'customer',
        ];
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/personal-data' => FakeHttpClient::json(self::verification('ver_123', 'approved', ['erasure' => $erasure])),
        ]);

        $result = $client->verifications('ver_123')->erasePersonalData([
            'reason_code' => ErasureReasonCode::CUSTOMER_REQUEST->value,
            'reason' => 'one-time public demo session',
        ]);

        $this->assertSame('ver_123', $result['id']);
        $this->assertSame($erasure, $result['erasure']);

        $expectedBody = json_encode(['reason_code' => 'customer_request', 'reason' => 'one-time public demo session']);
        $this->fake->assertSentCount(1);
        $sent = $this->fake->sent()[0];
        $this->assertSame('DELETE', $sent->method);
        $this->assertSame('https://api.test.com/v1/verifications/ver_123/personal-data', $sent->url);
        $this->assertSame($expectedBody, $sent->body?->bytes);
        $this->assertSame('application/json', $sent->header('Content-Type'));
        $this->assertSame(
            TimestampedSignature::forRequest($sent, 'DELETE/v1/verifications/ver_123/personal-data'.$expectedBody, 'test-secret-key'),
            $sent->header('X-HMAC-Signature'),
        );
    }

    public function test_erase_personal_data_is_not_retried_after_a_failed_erasure(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/personal-data' => FakeHttpClient::json(
                ['error' => ['code' => 'ERASURE_FAILED', 'message' => 'The erasure could not be completed and nothing was erased. It is safe to retry.']],
                503,
                ['Retry-After' => '3'],
            ),
        ], ['retry_delay' => 0]);

        try {
            $client->verifications('ver_123')->erasePersonalData(['reason_code' => 'test_data']);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame(503, $e->getCode());
            $this->assertSame('ERASURE_FAILED', $e->getErrorCode());
            $this->assertSame('3', $e->getResponse()?->header('Retry-After'));
        }

        $this->fake->assertSentCount(1);
    }

    public function test_erase_personal_data_is_not_retried_after_a_timeout(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/personal-data' => FakeHttpClient::timeout(),
        ], ['retry_delay' => 0]);

        try {
            $client->verifications('ver_123')->erasePersonalData(['reason_code' => 'test_data']);
            $this->fail('Expected a TransportException.');
        } catch (TransportException) {
        }

        $this->fake->assertSentCount(1);
    }

    public function test_erase_personal_data_is_retried_after_a_rate_limit(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/personal-data' => [
                FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT', 'message' => 'Too many requests.']], 429, ['Retry-After' => '1']),
                FakeHttpClient::json(self::verification('ver_123', 'declined')),
            ],
        ], ['retry_delay' => 0]);

        $result = $client->verifications('ver_123')->erasePersonalData(['reason_code' => 'retention_policy']);

        $this->assertSame('ver_123', $result['id']);
        $this->fake->assertSentCount(2);
    }

    /** @return iterable<string, array{int, string}> */
    public static function erasureRefusals(): iterable
    {
        yield 'still processing' => [409, 'VERIFICATION_PROCESSING'];
        yield 'another erasure running' => [409, 'ERASURE_IN_PROGRESS'];
        yield 'another workspace' => [403, 'VERIFICATION_MISMATCH'];
    }

    #[DataProvider('erasureRefusals')]
    public function test_erase_personal_data_refusals_carry_their_code_and_are_not_retried(int $status, string $code): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json(['error' => ['code' => $code, 'message' => 'Refused.']], $status, ['Retry-After' => '3']),
        ], ['retry_delay' => 0]);

        try {
            $client->verifications('ver_123')->erasePersonalData(['reason_code' => 'data_subject_request']);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame($status, $e->getCode());
            $this->assertSame($code, $e->getErrorCode());
        }

        $this->fake->assertSentCount(1);
    }

    public function test_erase_personal_data_of_a_verification_not_final_is_a_validation_exception(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json(['error' => ['code' => 'VERIFICATION_NOT_FINAL', 'message' => 'A verification in the review status cannot be erased.']], 422),
        ]);

        try {
            $client->verifications('ver_123')->erasePersonalData(['reason_code' => 'customer_request']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('VERIFICATION_NOT_FINAL', $e->getErrorCode());
        }
    }

    public function test_erase_personal_data_without_a_valid_reason_is_a_validation_exception_with_the_fields(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([
                'error' => ['code' => 'VALIDATION_ERROR', 'message' => 'The reason field is required when reason code is other.'],
                'errors' => ['reason' => ['The reason field is required when reason code is other.']],
            ], 422),
        ]);

        try {
            $client->verifications('ver_123')->erasePersonalData(['reason_code' => ErasureReasonCode::OTHER->value]);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('VALIDATION_ERROR', $e->getErrorCode());
            $this->assertSame(['reason'], array_keys($e->getErrors()));
        }
    }

    public function test_erase_personal_data_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Verification ID is required');

        $client->verifications()->erasePersonalData(['reason_code' => 'test_data']);
    }

    public function test_list_sends_a_signed_get_without_a_query(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications' => FakeHttpClient::json(['data' => [], 'next_cursor' => null]),
        ]);

        $result = $client->verifications()->list();

        $this->assertSame(['data' => [], 'next_cursor' => null], $result);

        $sent = $this->fake->sent()[0];
        $this->assertSame('GET', $sent->method);
        $this->assertSame('https://api.test.com/v1/verifications', $sent->url);
        $this->assertNull($sent->body);
        $this->assertSame(TimestampedSignature::forRequest($sent, 'GET/v1/verifications', 'test-secret-key'), $sent->header('X-HMAC-Signature'));
    }

    public function test_list_signs_the_query_as_the_api_normalizes_it(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications?*' => FakeHttpClient::json([
                'data' => [self::verification('ver_2', 'declined'), self::verification('ver_1', 'approved')],
                'next_cursor' => 'eyJpZCI6InZlcl8xIn0',
            ]),
        ]);

        $result = $client->verifications()->list([
            'status' => ['approved', 'declined'],
            'limit' => 2,
            'external_id' => 'user 42/ü',
            'cursor' => null,
        ]);

        $this->assertSame(['ver_2', 'ver_1'], array_column($result['data'], 'id'));
        $this->assertSame('eyJpZCI6InZlcl8xIn0', $result['next_cursor']);

        // Keys sorted, RFC 3986 encoding: the comma is %2C, the space %20, never +.
        $query = 'external_id=user%2042%2F%C3%BC&limit=2&status=approved%2Cdeclined';
        $sent = $this->fake->sent()[0];
        $this->assertSame('https://api.test.com/v1/verifications?'.$query, $sent->url);
        $this->assertSame('/v1/verifications?'.$query, $sent->path);
        $this->assertSame(TimestampedSignature::forRequest($sent, 'GET/v1/verifications?'.$query, 'test-secret-key'), $sent->header('X-HMAC-Signature'));
    }

    public function test_list_takes_the_status_filter_as_a_string_or_enum_cases(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications?*' => FakeHttpClient::json(['data' => [], 'next_cursor' => null]),
        ]);

        $client->verifications()->list(['status' => 'approved,declined']);
        $client->verifications()->list(['status' => [VerificationStatus::APPROVED, VerificationStatus::DECLINED]]);
        $client->verifications()->list(['status' => VerificationStatus::REVIEW, 'cursor' => 'abc']);

        $this->assertSame([
            'https://api.test.com/v1/verifications?status=approved%2Cdeclined',
            'https://api.test.com/v1/verifications?status=approved%2Cdeclined',
            'https://api.test.com/v1/verifications?cursor=abc&status=review',
        ], array_map(static fn (Request $request): string => $request->url, $this->fake->sent()));
    }

    public function test_list_leaves_out_null_entries_and_an_empty_status_list(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications' => FakeHttpClient::json(['data' => [], 'next_cursor' => null]),
        ]);

        $client->verifications()->list(['status' => [], 'external_id' => null, 'limit' => null]);

        $this->assertSame('https://api.test.com/v1/verifications', $this->fake->sent()[0]->url);
    }

    public function test_list_is_retried_after_a_server_error(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications?*' => [
                FakeHttpClient::json(['message' => 'Server Error'], 503),
                FakeHttpClient::json(['data' => [], 'next_cursor' => null]),
            ],
        ], ['retry_delay' => 0]);

        $result = $client->verifications()->list(['limit' => 5]);

        $this->assertSame([], $result['data']);
        $this->fake->assertSentCount(2);
    }

    public function test_set_test_outcome_posts_the_status_and_returns_the_verification(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/test-outcome' => FakeHttpClient::json(self::verification('ver_123', 'resubmission_requested')),
        ]);

        $result = $client->verifications('ver_123')->setTestOutcome(['status' => 'resubmission_requested', 'reason' => 'Blurry photo']);

        $this->assertSame('ver_123', $result['id']);
        $this->assertSame(VerificationStatus::RESUBMISSION_REQUESTED, VerificationStatus::tryFrom($result['status']));

        $expectedBody = json_encode(['status' => 'resubmission_requested', 'reason' => 'Blurry photo']);
        $sent = $this->fake->sent()[0];
        $this->assertSame('POST', $sent->method);
        $this->assertSame($expectedBody, $sent->body?->bytes);
        $this->assertSame(
            TimestampedSignature::forRequest($sent, 'POST/v1/verifications/ver_123/test-outcome'.$expectedBody, 'test-secret-key'),
            $sent->header('X-HMAC-Signature'),
        );
    }

    public function test_set_test_outcome_sends_the_document_values_in_the_body(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/test-outcome' => FakeHttpClient::json(self::verification('ver_123', 'approved')),
        ]);
        $data = [
            'status' => 'approved',
            'document' => ['type' => 'passport', 'first_name' => 'Ada', 'middle_name' => null, 'date_of_birth' => '2010-05-01'],
        ];

        $client->verifications('ver_123')->setTestOutcome($data);

        $expectedBody = json_encode($data);
        $sent = $this->fake->sent()[0];
        $this->assertSame($expectedBody, $sent->body?->bytes);
        $this->assertSame(
            TimestampedSignature::forRequest($sent, 'POST/v1/verifications/ver_123/test-outcome'.$expectedBody, 'test-secret-key'),
            $sent->header('X-HMAC-Signature'),
        );
    }

    public function test_set_test_outcome_without_a_document_sends_no_document_key(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/test-outcome' => FakeHttpClient::json(self::verification('ver_123', 'approved')),
        ]);

        $client->verifications('ver_123')->setTestOutcome(['status' => 'approved']);

        $this->assertSame('{"status":"approved"}', $this->fake->sent()[0]->body?->bytes);
    }

    public function test_set_test_outcome_is_not_retried_after_a_server_error(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/v1/verifications/ver_123/test-outcome' => FakeHttpClient::json(['message' => 'Server Error'], 500),
        ], ['retry_delay' => 0]);

        try {
            $client->verifications('ver_123')->setTestOutcome(['status' => 'approved']);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame(500, $e->getCode());
        }

        $this->fake->assertSentCount(1);
    }

    public function test_set_test_outcome_on_a_live_workspace_carries_test_workspace_only(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json(['error' => ['code' => 'TEST_WORKSPACE_ONLY', 'message' => 'The outcome can only be set in a test workspace.']], 403),
        ]);

        try {
            $client->verifications('ver_123')->setTestOutcome(['status' => 'approved']);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertSame('TEST_WORKSPACE_ONLY', $e->getErrorCode());
        }
    }

    public function test_set_test_outcome_on_a_final_verification_is_a_validation_exception(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json(['error' => ['code' => 'INVALID_STATUS', 'message' => 'The verification is already approved, a final status.']], 422),
        ]);

        try {
            $client->verifications('ver_123')->setTestOutcome(['status' => 'declined']);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame('INVALID_STATUS', $e->getErrorCode());
        }
    }

    public function test_set_test_outcome_throws_when_no_id(): void
    {
        $client = $this->makeFakedClient([
            'api.test.com/*' => FakeHttpClient::json([]),
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Verification ID is required');

        $client->verifications()->setTestOutcome(['status' => 'approved']);
    }
}
