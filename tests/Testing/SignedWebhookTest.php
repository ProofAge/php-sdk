<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Testing;

use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Testing\SignedWebhook;
use ProofAge\Sdk\Webhooks\WebhookVerifier;

class SignedWebhookTest extends TestCase
{
    public function test_an_empty_array_and_non_ascii_text_verify_as_signed(): void
    {
        $payload = ['verification_id' => 'v1', 'status' => 'approved', 'external_metadata' => [], 'note' => 'Jürgen / café'];
        $signed = SignedWebhook::make($payload, 'key', 'secret');

        $this->assertStringContainsString('Jürgen / café', $signed->body, 'ProofAge sends slashes and non-ASCII unescaped.');

        $delivery = (new WebhookVerifier('key', 'secret'))->parse($signed->headers, $signed->body);

        $this->assertSame('v1', $delivery->verificationId);
        $this->assertSame($payload, $delivery->payload);
    }

    public function test_the_default_timestamp_is_now_and_a_delivery_id_is_made_up(): void
    {
        $before = time();
        $first = SignedWebhook::make(['verification_id' => 'v', 'status' => 'approved'], 'key', 'secret');
        $second = SignedWebhook::make(['verification_id' => 'v', 'status' => 'approved'], 'key', 'secret');

        $this->assertGreaterThanOrEqual($before, (int) $first->headers['X-Timestamp']);
        $this->assertLessThanOrEqual(time(), (int) $first->headers['X-Timestamp']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $first->headers['X-ProofAge-Webhook-Delivery-Id']);
        $this->assertNotSame($first->headers['X-ProofAge-Webhook-Delivery-Id'], $second->headers['X-ProofAge-Webhook-Delivery-Id']);
    }

    public function test_the_headers_are_exactly_the_four_a_delivery_carries(): void
    {
        $signed = SignedWebhook::make(['verification_id' => 'v', 'status' => 'approved'], 'key', 'secret', 1700000000, 'd-1');

        $this->assertSame(['X-HMAC-Signature', 'X-Timestamp', 'X-Auth-Client', 'X-ProofAge-Webhook-Delivery-Id'], array_keys($signed->headers));
        $this->assertSame('1700000000', $signed->headers['X-Timestamp']);
        $this->assertSame('key', $signed->headers['X-Auth-Client']);
        $this->assertSame('d-1', $signed->headers['X-ProofAge-Webhook-Delivery-Id']);
    }
}
