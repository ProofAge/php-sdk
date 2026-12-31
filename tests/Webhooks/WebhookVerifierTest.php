<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Webhooks;

use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;
use ProofAge\Sdk\Webhooks\WebhookDelivery;
use ProofAge\Sdk\Webhooks\WebhookVerifier;

/**
 * The header-level check sequence of the Laravel middleware
 * (src/Middleware/VerifyWebhookSignature.php), framework-free. Codes and messages are
 * part of the documented contract and must not drift.
 */
class WebhookVerifierTest extends TestCase
{
    private const API_KEY = 'test-api-key';

    private const SECRET = 'test-secret-key';

    private function verifier(int $tolerance = 300): WebhookVerifier
    {
        return new WebhookVerifier(self::API_KEY, self::SECRET, $tolerance);
    }

    private function sign(string $body, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$body, self::SECRET);
    }

    /** @return array{string, string} [code, message] */
    private function failure(callable $call): array
    {
        try {
            $call();
        } catch (WebhookVerificationException $e) {
            $this->assertSame(401, $e->statusCode);

            return [$e->errorCode, $e->getMessage()];
        }

        $this->fail('Expected a WebhookVerificationException.');
    }

    public function test_constructor_rejects_empty_keys(): void
    {
        try {
            new WebhookVerifier('', self::SECRET);
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame('API key is required', $e->getMessage());
        }

        try {
            new WebhookVerifier(self::API_KEY, '');
            $this->fail('Expected a ProofAgeException.');
        } catch (ProofAgeException $e) {
            $this->assertSame('Secret key is required', $e->getMessage());
        }
    }

    public function test_a_valid_delivery_passes(): void
    {
        $body = '{"verification_id":"ver_1","status":"approved"}';
        $timestamp = time();

        $this->verifier()->verify($this->sign($body, $timestamp), (string) $timestamp, self::API_KEY, $body);

        $this->addToAssertionCount(1);
    }

    public function test_missing_signature(): void
    {
        $this->assertSame(
            ['MISSING_SIGNATURE', 'X-HMAC-Signature header is required'],
            $this->failure(fn () => $this->verifier()->verify(null, (string) time(), self::API_KEY, '{}')),
        );
        $this->assertSame(
            ['MISSING_SIGNATURE', 'X-HMAC-Signature header is required'],
            $this->failure(fn () => $this->verifier()->verify('', (string) time(), self::API_KEY, '{}')),
        );
    }

    public function test_missing_timestamp(): void
    {
        $this->assertSame(
            ['MISSING_TIMESTAMP', 'X-Timestamp header is required'],
            $this->failure(fn () => $this->verifier()->verify('sig', null, self::API_KEY, '{}')),
        );
    }

    public function test_missing_auth_client(): void
    {
        $this->assertSame(
            ['MISSING_AUTH_CLIENT', 'X-Auth-Client header is required'],
            $this->failure(fn () => $this->verifier()->verify('sig', (string) time(), null, '{}')),
        );
    }

    public function test_invalid_auth_client(): void
    {
        $this->assertSame(
            ['INVALID_AUTH_CLIENT', 'X-Auth-Client header is invalid'],
            $this->failure(fn () => $this->verifier()->verify('sig', (string) time(), 'wrong-client', '{}')),
        );
        $this->assertSame(
            ['INVALID_AUTH_CLIENT', 'X-Auth-Client header is invalid'],
            $this->failure(fn () => $this->verifier()->verify('sig', (string) time(), self::API_KEY.'x', '{}')),
        );
        $this->assertSame(
            ['INVALID_AUTH_CLIENT', 'X-Auth-Client header is invalid'],
            $this->failure(fn () => $this->verifier()->verify('sig', (string) time(), substr(self::API_KEY, 0, -1), '{}')),
        );
    }

    /**
     * The API key is a credential and is compared in constant time. Timing cannot be
     * asserted behaviourally, so this pins the call itself: a refactor that brings `!==`
     * back must change this test on purpose.
     */
    public function test_the_api_key_is_compared_with_hash_equals(): void
    {
        $source = (string) file_get_contents((string) (new \ReflectionClass(WebhookVerifier::class))->getFileName());

        $this->assertStringContainsString('hash_equals($this->apiKey, $authClient)', $source);
        $this->assertStringNotContainsString('$this->apiKey !== $authClient', $source);
        $this->assertStringNotContainsString('$this->apiKey === $authClient', $source);
    }

    public function test_timestamp_too_old_or_in_the_future(): void
    {
        $body = '{}';
        $old = time() - 600;
        $future = time() + 600;

        $this->assertSame(
            ['TIMESTAMP_TOO_OLD', 'Timestamp is too old'],
            $this->failure(fn () => $this->verifier()->verify($this->sign($body, $old), (string) $old, self::API_KEY, $body)),
        );
        $this->assertSame(
            ['TIMESTAMP_TOO_OLD', 'Timestamp is too old'],
            $this->failure(fn () => $this->verifier()->verify($this->sign($body, $future), (string) $future, self::API_KEY, $body)),
        );

        $this->verifier(1000)->verify($this->sign($body, $old), (string) $old, self::API_KEY, $body);
        $this->addToAssertionCount(1);
    }

    public function test_invalid_signature(): void
    {
        $this->assertSame(
            ['INVALID_SIGNATURE', 'HMAC signature is invalid'],
            $this->failure(fn () => $this->verifier()->verify('invalid-signature', (string) time(), self::API_KEY, '{}')),
        );
    }

    public function test_checks_run_in_the_documented_order(): void
    {
        // Everything is wrong; the first check in the sequence is the one reported.
        [$code] = $this->failure(fn () => $this->verifier()->verify(null, null, null, ''));
        $this->assertSame('MISSING_SIGNATURE', $code);

        [$code] = $this->failure(fn () => $this->verifier()->verify('bad', null, null, ''));
        $this->assertSame('MISSING_TIMESTAMP', $code);

        [$code] = $this->failure(fn () => $this->verifier()->verify('bad', '1', null, ''));
        $this->assertSame('MISSING_AUTH_CLIENT', $code);

        [$code] = $this->failure(fn () => $this->verifier()->verify('bad', '1', 'wrong', ''));
        $this->assertSame('INVALID_AUTH_CLIENT', $code);

        [$code] = $this->failure(fn () => $this->verifier()->verify('bad', '1', self::API_KEY, ''));
        $this->assertSame('TIMESTAMP_TOO_OLD', $code);
    }

    public function test_a_re_serialised_body_is_refused(): void
    {
        $sent = '{"ip_timezone":"Europe\/Berlin"}';
        $signed = '{"ip_timezone":"Europe/Berlin"}';
        $timestamp = time();

        [$code] = $this->failure(fn () => $this->verifier()->verify($this->sign($signed, $timestamp), (string) $timestamp, self::API_KEY, $sent));

        $this->assertSame('INVALID_SIGNATURE', $code);
    }

    public function test_a_body_over_max_body_bytes_is_refused_with_413_before_any_other_check(): void
    {
        $verifier = new WebhookVerifier(self::API_KEY, self::SECRET, 300, 10);

        try {
            $verifier->verify(null, null, null, str_repeat('x', 11));
            $this->fail('Expected a WebhookVerificationException.');
        } catch (WebhookVerificationException $e) {
            $this->assertSame('PAYLOAD_TOO_LARGE', $e->errorCode);
            $this->assertSame(413, $e->statusCode);
        }
    }

    public function test_a_body_of_exactly_max_body_bytes_passes(): void
    {
        $body = '{"status":"approved"}';
        $timestamp = time();

        (new WebhookVerifier(self::API_KEY, self::SECRET, 300, strlen($body)))
            ->verify($this->sign($body, $timestamp), (string) $timestamp, self::API_KEY, $body);

        $this->addToAssertionCount(1);
    }

    public function test_the_default_limit_is_1_mib(): void
    {
        $this->assertSame(1024 * 1024, WebhookVerifier::DEFAULT_MAX_BODY_BYTES);
        $body = '{"note":"'.str_repeat('x', 1024 * 1024).'"}';
        $timestamp = time();

        try {
            $this->verifier()->verify($this->sign($body, $timestamp), (string) $timestamp, self::API_KEY, $body);
            $this->fail('Expected a WebhookVerificationException.');
        } catch (WebhookVerificationException $e) {
            $this->assertSame('PAYLOAD_TOO_LARGE', $e->errorCode);
        }
    }

    public function test_constructor_rejects_a_max_body_bytes_below_1(): void
    {
        $this->expectException(ProofAgeException::class);

        new WebhookVerifier(self::API_KEY, self::SECRET, 300, 0);
    }

    public function test_verify_headers_looks_headers_up_case_insensitively_and_accepts_lists(): void
    {
        $body = '{"status":"approved"}';
        $timestamp = time();

        $this->verifier()->verifyHeaders([
            'x-hmac-signature' => $this->sign($body, $timestamp),
            'X-TIMESTAMP' => [(string) $timestamp],
            'X-Auth-Client' => self::API_KEY,
            'X-ProofAge-Webhook-Delivery-Id' => 'dlv_1',
        ], $body);

        $this->addToAssertionCount(1);

        $this->assertSame(
            ['MISSING_TIMESTAMP', 'X-Timestamp header is required'],
            $this->failure(fn () => $this->verifier()->verifyHeaders(['X-HMAC-Signature' => 'sig', 'X-Auth-Client' => self::API_KEY], $body)),
        );
    }

    public function test_a_header_named_with_a_digit_is_ignored_not_a_type_error(): void
    {
        $timestamp = time();
        $body = '{"verification_id":"v","status":"approved"}';
        // PHP turns the key "1" into an int.
        $headers = [1 => 'x', 'X-HMAC-Signature' => $this->sign($body, $timestamp), 'X-Timestamp' => (string) $timestamp, 'X-Auth-Client' => self::API_KEY];

        $this->verifier()->verifyHeaders($headers, $body);
        $this->assertSame('v', $this->verifier()->parse($headers, $body)->verificationId);

        unset($headers['X-HMAC-Signature']);

        $this->assertSame('MISSING_SIGNATURE', $this->failure(fn () => $this->verifier()->verifyHeaders($headers, $body))[0]);
        $this->assertNull(WebhookDelivery::fromVerified([1 => 'x'], $body)->deliveryId);
    }
}
