<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Resources;

use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Enums\VerificationReason;
use ProofAge\Sdk\Testing\FakeHttpClient;
use ProofAge\Sdk\Testing\SignedWebhook;
use ProofAge\Sdk\Webhooks\WebhookVerifier;

class ExpectedDetailsTest extends TestCase
{
    private const BLOCK = [
        'result' => 'mismatch',
        'fields' => [
            'first_name' => ['result' => 'match', 'expected' => 'Ada', 'document' => 'ADA'],
            'last_name' => ['result' => 'mismatch', 'expected' => 'Smith', 'document' => 'LOVELACE'],
        ],
    ];

    public function test_create_sends_expected_details(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::json(['id' => 'ver_1'], 201)]);
        $expected = ['first_name' => 'Ada', 'last_name' => 'Smith', 'date_of_birth' => '1998-04-03'];

        $this->client($fake)->verifications()->create(['expected_details' => $expected]);

        $this->assertSame(['expected_details' => $expected], json_decode((string) $fake->sent()[0]->body?->bytes, true));
    }

    public function test_a_verification_carries_the_block_and_the_review_reason(): void
    {
        $fake = new FakeHttpClient(['*' => FakeHttpClient::json([
            'id' => 'ver_1',
            'status' => 'review',
            'reason' => 'expected_details.name.mismatch',
            'expected_details' => self::BLOCK,
        ])]);

        $verification = $this->client($fake)->verifications('ver_1')->get();

        $this->assertNotNull($verification);
        $this->assertSame(self::BLOCK, $verification['expected_details'] ?? null);
        $this->assertSame(VerificationReason::OUTCOME_REVIEW, VerificationReason::from((string) $verification['reason'])->outcome());
    }

    public function test_a_webhook_carries_the_block(): void
    {
        $signed = SignedWebhook::make([
            'verification_id' => 'ver_1',
            'event' => 'status.updated',
            'status' => 'review',
            'reason' => 'expected_details.name.mismatch',
            'expected_details' => self::BLOCK,
        ], 'key', 'secret');

        $delivery = (new WebhookVerifier('key', 'secret'))->parse($signed->headers, $signed->body);

        $this->assertSame(self::BLOCK, $delivery->payload['expected_details']);
        $this->assertSame('expected_details', $delivery->reasonCase()?->scope());
    }

    private function client(FakeHttpClient $fake): Client
    {
        return new Client([
            'api_key' => 'test-api-key',
            'secret_key' => 'test-secret-key',
            'base_url' => 'https://api.test.com',
            'version' => 'v1',
        ], $fake);
    }
}
