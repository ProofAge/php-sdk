<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\RateLimitException;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Testing\FakeHttpClient;

/**
 * Runs retry.json: a client over a fake transport that answers the case's steps, a fake sleep that
 * records each wait and advances a fake clock, and a clock that starts at the fixture clock.
 */
class RetryTest extends TestCase
{
    private const CLOCK_START = 1795049078;

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function sequences(): iterable
    {
        return Fixtures::cases('retry.json', 'retry.sequence');
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $file
     */
    #[DataProvider('sequences')]
    public function test_a_response_sequence_gives_the_attempts_waits_and_outcome(array $case, array $file): void
    {
        Fixtures::executed($case['kind']);
        $operation = $file['operations'][$case['operation']];
        $config = ($case['config'] ?? []) + $file['defaults'];

        // One counter in microseconds: the fake sleep adds to it, the fake clock reads it.
        $elapsedMicroseconds = 0;
        /** @var list<array{float, int}> $sleeps request count when the sleep ran, microseconds */
        $sleeps = [];
        $fake = new FakeHttpClient;
        $requestCount = 0;

        $steps = array_map(static function (array $step) use ($operation, &$requestCount): callable {
            return static function () use ($step, $operation, &$requestCount) {
                $requestCount++;

                if (isset($step['transport'])) {
                    throw new TransportException('transport failure', 0, requestMayHaveBeenSent: $step['transport'] === 'sent');
                }

                $response = $step['success'] ?? false ? $operation['success'] : $step['response'];

                return FakeHttpClient::raw($response['body'], $response['status'], $response['headers']);
            };
        }, $case['steps']);
        $fake->on('*', $steps);

        $client = new Client(
            ['api_key' => 'vector-api-key-2026', 'secret_key' => 'vector-secret-2026', 'retry_attempts' => $config['max_attempts'], 'retry_after_cap' => $config['retry_after_cap']],
            $fake,
            sleep: static function (int $microseconds) use (&$elapsedMicroseconds, &$sleeps, &$requestCount): void {
                $sleeps[] = [$requestCount, $microseconds];
                $elapsedMicroseconds += $microseconds;
            },
            clock: static function () use (&$elapsedMicroseconds): int {
                return self::CLOCK_START + intdiv($elapsedMicroseconds, 1_000_000);
            },
        );

        $expect = $case['expect'];
        $result = null;
        $error = null;

        try {
            $result = $this->call($client, $case['operation'], $operation, $case['idempotency_key'] ?? null);
        } catch (ProofAgeException $caught) {
            $error = $caught;
        }

        $sent = $fake->sent();
        $this->assertCount($expect['attempts'], $sent, 'attempts');

        // The wait of a gap is the sum of the sleeps between two requests. The gap that precedes an
        // uncounted resend is left out, and only the gaps before a counted retry are compared.
        $gaps = array_fill(0, max(0, count($sent) - 1), 0.0);

        foreach ($sleeps as [$requestsBefore, $microseconds]) {
            $gaps[$requestsBefore - 1] = ($gaps[$requestsBefore - 1] ?? 0.0) + $microseconds / 1_000_000;
        }

        $resendGaps = $this->resendGaps($case['steps']);
        $recorded = [];

        foreach ($gaps as $index => $seconds) {
            if (! in_array($index, $resendGaps, true)) {
                $recorded[] = $seconds;
            }
        }

        $this->assertCount(count($expect['waits']), $recorded, 'waits: '.json_encode($recorded));

        foreach ($expect['waits'] as $index => $wait) {
            if ($wait === 'backoff') {
                $this->assertGreaterThan(0, $recorded[$index], "wait {$index} is a backoff");

                continue;
            }

            if ($operation['method'] === 'GET') {
                $this->assertEqualsWithDelta($wait, $recorded[$index], 0.0001, "wait {$index} is exact on a GET");
            } else {
                $this->assertGreaterThanOrEqual($wait - 0.0001, $recorded[$index], "wait {$index}");
                $this->assertLessThanOrEqual($wait + 1.1, $recorded[$index], "wait {$index}");
            }
        }

        $outcome = $expect['outcome'];

        if ($outcome['result'] === 'success') {
            $this->assertNull($error, 'expected success, got '.($error === null ? '' : $error::class.': '.$error->getMessage()));
        } else {
            $this->assertNotNull($error, 'expected an error');
            Fixtures::assertErrorKind($error, $outcome['error_kind']);
            $this->assertSame($outcome['status'] ?? 0, $error->getCode());
            $this->assertSame($outcome['code'], $error->getErrorCode());

            if (array_key_exists('retry_after', $outcome)) {
                $this->assertInstanceOf(RateLimitException::class, $error);
                $this->assertSame($outcome['retry_after'], $error->retryAfter);
            }
        }

        $previousTimestamp = null;
        $keys = [];

        foreach ($sent as $request) {
            $this->assertNotNull($request->header('X-HMAC-Signature'));
            $timestamp = (int) $request->header('X-Timestamp');

            if ($previousTimestamp !== null) {
                $this->assertGreaterThan($previousTimestamp, $timestamp, 'each attempt is signed again');
            }

            $previousTimestamp = $timestamp;
            $keys[] = $request->header('Idempotency-Key');
        }

        if ($operation['keyed']) {
            $this->assertCount(1, array_unique($keys), 'one Idempotency-Key on every attempt');
            $this->assertNotNull($keys[0]);

            if (isset($case['idempotency_key'])) {
                $this->assertSame($case['idempotency_key'], $keys[0]);
            }
        } else {
            $this->assertSame([null], array_unique($keys), 'no Idempotency-Key on an unkeyed operation');
        }
    }

    /**
     * The indexes of the gaps that precede an uncounted resend: after a 401 REPLAYED_REQUEST or a
     * 401 TIMESTAMP_OUT_OF_RANGE that the SDK answers with one more request.
     *
     * @param  list<array<string, mixed>>  $steps
     * @return list<int>
     */
    private function resendGaps(array $steps): array
    {
        $gaps = [];
        $seen = [];

        foreach ($steps as $index => $step) {
            $code = isset($step['response']) ? (json_decode($step['response']['body'], true)['error']['code'] ?? null) : null;

            if ($code === 'REPLAYED_REQUEST' && ! in_array('replay', $seen, true) && isset($steps[$index + 1])) {
                $gaps[] = $index;
                $seen[] = 'replay';
            }

            if ($code === 'TIMESTAMP_OUT_OF_RANGE' && ! in_array('skew', $seen, true) && isset($steps[$index + 1]) && isset($step['response']['headers']['Date'])) {
                $gaps[] = $index;
                $seen[] = 'skew';
            }
        }

        return $gaps;
    }

    /**
     * @param  array<string, mixed>  $operation
     */
    private function call(Client $client, string $name, array $operation, ?string $idempotencyKey): mixed
    {
        return match ($name) {
            'getVerification' => $client->verifications()->find($operation['args']['verification']),
            'createVerification' => $client->verifications()->create(['external_id' => 'fixture'], $idempotencyKey),
            'submitVerification' => $client->verifications($operation['args']['verification'])->submit(),
            'deleteWebhookSubscription' => $client->webhookSubscriptions()->delete($operation['args']['subscription']),
            'erasePersonalData' => $client->verifications($operation['args']['verification'])->erasePersonalData(['reason_code' => 'test_data']),
            default => throw new \UnexpectedValueException("Unknown operation {$name}"),
        };
    }

    public static function tearDownAfterClass(): void
    {
        Fixtures::assertExecuted('retry.sequence');

        parent::tearDownAfterClass();
    }
}
