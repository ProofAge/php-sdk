<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Testing\FakeHttpClient;

/** Runs path-encoding.json: an id is sent as exactly one path segment, or the call is refused and nothing is sent. */
class PathEncodingTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function segments(): iterable
    {
        return Fixtures::cases('path-encoding.json', 'path.segment');
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $file
     */
    #[DataProvider('segments')]
    public function test_an_id_is_sent_as_one_segment_or_refused(array $case, array $file): void
    {
        Fixtures::executed($case['kind']);
        $fake = new FakeHttpClient(['*' => FakeHttpClient::json([])]);
        $client = new Client(['api_key' => 'vector-api-key-2026', 'secret_key' => $file['secret'], 'retry_attempts' => 1], $fake);
        $args = $case['args'];
        $expect = $case['expect'];

        try {
            match ($case['operation']) {
                'getVerification' => $client->verifications()->find($args['verification']),
                'submitVerification' => $client->verifications($args['verification'])->submit(),
                'downloadVerificationMedia' => $client->verifications($args['verification'])->downloadMedia($args['media']),
                'deleteWebhookSubscription' => $client->webhookSubscriptions()->delete($args['subscription']),
                default => throw new \UnexpectedValueException("Unknown operation {$case['operation']}"),
            };
        } catch (\InvalidArgumentException) {
            $this->assertTrue(($expect['may_reject'] ?? false) || ($expect['rejected'] ?? false), 'this id must not be refused');
            $fake->assertNothingSent();

            return;
        }

        $this->assertArrayNotHasKey('rejected', $expect, 'this id must be refused');
        $this->assertCount(1, $fake->sent());

        $request = $fake->sent()[0];
        $method = $file['operations'][$case['operation']]['method'];

        $this->assertSame($method, $request->method);
        $this->assertStringEndsWith($expect['path'], $request->url);
        $this->assertSame(hash_hmac('sha256', $request->header('X-Timestamp').'.'.$method.$expect['path'], $file['secret']), $request->header('X-HMAC-Signature'));
    }

    public static function tearDownAfterClass(): void
    {
        Fixtures::assertExecuted('path.segment');

        parent::tearDownAfterClass();
    }
}
