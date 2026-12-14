<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Webhooks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Enums\VerificationReason;
use ProofAge\Sdk\Enums\VerificationStatus;
use ProofAge\Sdk\Enums\WebhookEvent;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;
use ProofAge\Sdk\Testing\SignedWebhook;
use ProofAge\Sdk\Webhooks\WebhookDelivery;
use ProofAge\Sdk\Webhooks\WebhookSignatureVerifier;
use ProofAge\Sdk\Webhooks\WebhookVerifier;

class WebhookDeliveryTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function notWebhooks(): iterable
    {
        yield 'empty list' => ['[]'];
        yield 'a string' => ['"x"'];
        yield 'null' => ['null'];
        yield 'empty object' => ['{}'];
        yield 'a list' => ['[{"verification_id":"v","status":"approved"}]'];
        yield 'not JSON' => ['<html>'];
        yield 'no status' => ['{"verification_id":"v"}'];
        yield 'no verification id' => ['{"status":"approved"}'];
        yield 'status of the wrong type' => ['{"verification_id":"v","status":1}'];
        yield 'verification id of the wrong type' => ['{"verification_id":7,"status":"approved"}'];
        yield 'reason of the wrong type' => ['{"verification_id":"v","status":"declined","reason":["x"]}'];
        yield 'event of the wrong type' => ['{"verification_id":"v","status":"declined","event":5}'];
    }

    #[DataProvider('notWebhooks')]
    public function test_a_verified_body_that_is_not_a_webhook_is_refused(string $body): void
    {
        try {
            WebhookDelivery::fromVerified([], $body);
            $this->fail('Expected INVALID_PAYLOAD.');
        } catch (WebhookVerificationException $e) {
            $this->assertSame('INVALID_PAYLOAD', $e->errorCode);
            $this->assertSame(400, $e->statusCode);
        }
    }

    public function test_a_correctly_signed_body_that_is_not_a_webhook_is_refused_by_parse(): void
    {
        $verifier = new WebhookVerifier('key', 'secret');
        $timestamp = time();

        foreach (['[]', '"x"', 'null', '{"verification_id":"v","status":1}', '{"verification_id":"v","status":"declined","reason":["x"]}'] as $body) {
            $headers = ['X-HMAC-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, 'secret'), 'X-Timestamp' => (string) $timestamp, 'X-Auth-Client' => 'key'];

            try {
                $verifier->parse($headers, $body);
                $this->fail("Expected INVALID_PAYLOAD for {$body}.");
            } catch (WebhookVerificationException $e) {
                $this->assertSame('INVALID_PAYLOAD', $e->errorCode, $body);
            }
        }
    }

    public function test_a_payload_without_event_is_a_status_update_and_null_is_read_the_same(): void
    {
        $without = WebhookDelivery::fromVerified([], '{"verification_id":"v","status":"approved"}');
        $null = WebhookDelivery::fromVerified([], '{"verification_id":"v","status":"approved","event":null}');

        foreach ([$without, $null] as $delivery) {
            $this->assertSame('status.updated', $delivery->event);
            $this->assertSame(WebhookEvent::STATUS_UPDATED, $delivery->eventCase());
            $this->assertTrue($delivery->isDecision());
        }

        $this->assertFalse(WebhookDelivery::fromVerified([], '{"verification_id":"v","status":"approved","event":"data.updated"}')->isDecision());
    }

    public function test_the_typed_accessors_are_null_for_a_value_this_version_does_not_know(): void
    {
        $known = WebhookDelivery::fromVerified([], '{"verification_id":"v","status":"declined","reason":"aml.blocklist.face_match","event":"data.updated"}');

        $this->assertSame(VerificationStatus::DECLINED, $known->statusCase());
        $this->assertSame(VerificationReason::AML_BLOCKLIST_FACE_MATCH, $known->reasonCase());
        $this->assertSame(WebhookEvent::DATA_UPDATED, $known->eventCase());

        $unknown = WebhookDelivery::fromVerified([], '{"verification_id":"v","status":"later","reason":"x.y","event":"z"}');

        $this->assertNull($unknown->statusCase());
        $this->assertNull($unknown->reasonCase());
        $this->assertNull($unknown->eventCase());
        $this->assertSame('later', $unknown->status);

        $resubmission = WebhookDelivery::fromVerified([], '{"verification_id":"v","status":"resubmission_requested"}');
        $this->assertNull($resubmission->reason);
        $this->assertNull($resubmission->reasonCase());
        $this->assertSame(['verification_id' => 'v', 'status' => 'resubmission_requested'], $resubmission->payload);
    }

    public function test_a_header_list_and_any_letter_case_give_the_delivery_id(): void
    {
        $body = '{"verification_id":"v","status":"approved"}';

        $this->assertSame('d-1', WebhookDelivery::fromVerified(['x-proofage-webhook-delivery-id' => 'd-1'], $body)->deliveryId);
        $this->assertSame('d-2', WebhookDelivery::fromVerified(['X-PROOFAGE-WEBHOOK-DELIVERY-ID' => ['d-2', 'd-3']], $body)->deliveryId);
        $this->assertNull(WebhookDelivery::fromVerified([], $body)->deliveryId);
        $this->assertNull(WebhookDelivery::fromVerified(['X-ProofAge-Webhook-Delivery-Id' => ''], $body)->deliveryId);
        $this->assertNull(WebhookDelivery::fromVerified(['X-ProofAge-Webhook-Delivery-Id' => []], $body)->deliveryId);
    }

    public function test_a_subclass_overriding_is_timestamp_valid_still_loads(): void
    {
        $verifier = new class('secret') extends WebhookSignatureVerifier
        {
            public function isTimestampValid(int $timestamp): bool
            {
                return $timestamp === 42;
            }
        };

        $this->assertTrue($verifier->isTimestampValid(42));
        $this->assertFalse($verifier->isTimestampValid(43));
    }

    public function test_the_clock_decides_the_window_edge_inclusively(): void
    {
        $verifier = new WebhookSignatureVerifier('secret', 300, static fn (): int => 1000);

        $this->assertTrue($verifier->isTimestampValid(700));
        $this->assertTrue($verifier->isTimestampValid(1300));
        $this->assertFalse($verifier->isTimestampValid(699));
        $this->assertFalse($verifier->isTimestampValid(1301));
    }

    public function test_parse_reads_what_the_helper_signed(): void
    {
        $signed = SignedWebhook::make(['verification_id' => 'v1', 'status' => 'declined', 'reason' => 'selfie.liveness.failed'], 'key', 'secret', deliveryId: 'abc');
        $delivery = (new WebhookVerifier('key', 'secret'))->parse($signed->headers, $signed->body);

        $this->assertSame('v1', $delivery->verificationId);
        $this->assertSame('abc', $delivery->deliveryId);
        $this->assertSame(VerificationReason::SELFIE_LIVENESS_FAILED, $delivery->reasonCase());
    }
}
