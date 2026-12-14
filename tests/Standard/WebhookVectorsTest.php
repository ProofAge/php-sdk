<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;
use ProofAge\Sdk\Testing\SignedWebhook;
use ProofAge\Sdk\Webhooks\WebhookVerifier;

/** Runs webhook-vectors.json: verifying a received webhook, and the helper that builds a signed one. */
class WebhookVectorsTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function verifyCases(): iterable
    {
        return Fixtures::cases('webhook-vectors.json', 'webhook.verify');
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function signCases(): iterable
    {
        return Fixtures::cases('webhook-vectors.json', 'webhook.sign');
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $file
     */
    #[DataProvider('verifyCases')]
    public function test_a_received_webhook_is_verified_and_read(array $case, array $file): void
    {
        Fixtures::executed($case['kind']);
        $verifier = new WebhookVerifier($file['api_key'], $file['secret'], $case['tolerance'] ?? $file['tolerance'], clock: static fn (): int => $case['now']);
        $expect = $case['expect'];

        if (! $expect['valid']) {
            try {
                $verifier->parse($case['headers'], $case['body']);
                $this->fail('Expected a WebhookVerificationException.');
            } catch (WebhookVerificationException $error) {
                $this->assertInstanceOf(ProofAgeException::class, $error);
                $this->assertSame($expect['code'], $error->errorCode);
            }

            return;
        }

        $delivery = $verifier->parse($case['headers'], $case['body']);
        $event = $expect['event'];

        $this->assertSame($event['verification_id'], $delivery->verificationId);
        $this->assertSame($event['event'], $delivery->event);
        $this->assertSame($event['status'], $delivery->status);
        $this->assertSame($event['reason'], $delivery->reason);
        $this->assertSame($event['delivery_id'], $delivery->deliveryId);

        $cases = ['event' => $delivery->eventCase(), 'status' => $delivery->statusCase(), 'reason' => $delivery->reasonCase()];

        foreach ($expect['unknown'] ?? [] as $field) {
            $this->assertNull($cases[$field], "{$field} is a value this SDK version does not know");
        }
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $file
     */
    #[DataProvider('signCases')]
    public function test_the_helper_signs_the_bytes_it_returns(array $case, array $file): void
    {
        Fixtures::executed($case['kind']);
        $signed = SignedWebhook::make($case['payload'], $file['api_key'], $file['secret'], $case['timestamp'], $case['delivery_id'] ?? null);

        $this->assertEquals($case['payload'], json_decode($signed->body, true, 512, JSON_THROW_ON_ERROR));
        $this->assertSame(hash_hmac('sha256', $case['timestamp'].'.'.$signed->body, $file['secret']), $signed->headers['X-HMAC-Signature']);
        $this->assertSame((string) $case['timestamp'], $signed->headers['X-Timestamp']);
        $this->assertSame($file['api_key'], $signed->headers['X-Auth-Client']);

        if (isset($case['delivery_id'])) {
            $this->assertSame($case['delivery_id'], $signed->headers['X-ProofAge-Webhook-Delivery-Id']);
        } else {
            $this->assertNotSame('', $signed->headers['X-ProofAge-Webhook-Delivery-Id']);
        }

        $delivery = (new WebhookVerifier($file['api_key'], $file['secret'], clock: static fn (): int => $case['timestamp']))->parse($signed->headers, $signed->body);

        $this->assertSame($signed->headers['X-ProofAge-Webhook-Delivery-Id'], $delivery->deliveryId);
    }

    public static function tearDownAfterClass(): void
    {
        Fixtures::assertExecuted('webhook.verify', 'webhook.sign');

        parent::tearDownAfterClass();
    }
}
