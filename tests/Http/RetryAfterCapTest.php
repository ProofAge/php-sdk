<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Exceptions\ConflictException;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\RateLimitException;
use ProofAge\Sdk\Http\Response;
use ProofAge\Sdk\Testing\FakeHttpClient;

class RetryAfterCapTest extends TestCase
{
    /** @var list<int> */
    private array $sleeps = [];

    /**
     * @param  array<string, mixed>  $config
     * @param  list<Response>  $answers
     */
    private function client(array $config, array $answers, ?FakeHttpClient &$fake = null): Client
    {
        $fake = new FakeHttpClient(['*' => $answers]);

        return new Client(['api_key' => 'k', 'secret_key' => 's'] + $config, $fake, sleep: function (int $microseconds): void {
            $this->sleeps[] = $microseconds;
        });
    }

    public function test_a_zero_cap_raises_the_rate_limit_error_at_once(): void
    {
        $client = $this->client(['retry_after_cap' => 0], [FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429, ['Retry-After' => '5']), FakeHttpClient::json([])], $fake);

        try {
            $client->verifications()->find('ver_1');
            $this->fail('Expected a RateLimitException.');
        } catch (RateLimitException $e) {
            $this->assertSame(5, $e->retryAfter);
            $this->assertSame(429, $e->getCode());
        }

        $fake->assertSentCount(1);
        $this->assertSame([], $this->sleeps);
    }

    public function test_the_default_cap_waits_out_sixty_seconds_and_raises_above_it(): void
    {
        $client = $this->client([], [FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429, ['Retry-After' => '60']), FakeHttpClient::json(['id' => 'ver_1'])], $fake);

        $this->assertSame(['id' => 'ver_1'], $client->verifications()->find('ver_1'));
        $this->assertSame([60_000_000], $this->sleeps);

        $this->sleeps = [];
        $client = $this->client([], [FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429, ['Retry-After' => '61']), FakeHttpClient::json([])], $fake);

        try {
            $client->verifications()->find('ver_1');
            $this->fail('Expected a RateLimitException.');
        } catch (RateLimitException $e) {
            $this->assertSame(61, $e->retryAfter);
        }

        $fake->assertSentCount(1);
        $this->assertSame([], $this->sleeps);
    }

    public function test_an_in_progress_409_above_the_cap_raises_the_conflict_error(): void
    {
        $client = $this->client(['retry_after_cap' => 2], [FakeHttpClient::json(['error' => ['code' => 'IDEMPOTENCY_KEY_IN_PROGRESS']], 409, ['Retry-After' => '3']), FakeHttpClient::json([])], $fake);

        $this->expectException(ConflictException::class);

        try {
            $client->verifications()->create(['external_id' => 'x']);
        } finally {
            $fake->assertSentCount(1);
        }
    }

    public function test_an_unreadable_retry_after_is_a_backoff_and_never_a_type_error(): void
    {
        foreach (['Wed, 21 Oct 2026 07:28:00 GMT', '1.5', '-1', '99999999999999999999'] as $header) {
            $this->sleeps = [];
            $client = $this->client(['retry_attempts' => 3], [
                FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429, ['Retry-After' => $header]),
                FakeHttpClient::json(['id' => 'ver_1']),
            ], $fake);

            $this->assertSame(['id' => 'ver_1'], $client->verifications()->find('ver_1'));
            $this->assertSame([1_000_000], $this->sleeps, $header);
        }
    }

    public function test_reauth_rate_limited_is_raised_at_once_with_no_wait_on_every_method(): void
    {
        foreach (['find' => fn (Client $c) => $c->verifications()->find('ver_1'), 'create' => fn (Client $c) => $c->verifications()->create(['external_id' => 'x'])] as $name => $call) {
            $client = $this->client([], [FakeHttpClient::json(['error' => ['code' => 'REAUTH_RATE_LIMITED']], 429, ['Retry-After' => '3600']), FakeHttpClient::json([])], $fake);

            try {
                $call($client);
                $this->fail('Expected a RateLimitException.');
            } catch (RateLimitException $e) {
                $this->assertNull($e->retryAfter, $name);
            }

            $fake->assertSentCount(1);
        }

        $this->assertSame([], $this->sleeps);
    }

    /** @return iterable<string, array{mixed}> */
    public static function badCaps(): iterable
    {
        yield 'negative' => [-1];
        yield 'float' => [1.5];
        yield 'text' => ['x'];
        yield 'null' => [null];
    }

    #[DataProvider('badCaps')]
    public function test_retry_after_cap_must_be_a_non_negative_integer(mixed $cap): void
    {
        $this->expectException(ProofAgeException::class);
        $this->expectExceptionMessageMatches('/retry_after_cap must be a non-negative integer/');

        new Client(['api_key' => 'k', 'secret_key' => 's', 'retry_after_cap' => $cap], new FakeHttpClient);
    }

    public function test_the_cap_accepts_an_integer_string_as_getenv_gives_it(): void
    {
        $client = $this->client(['retry_after_cap' => '5'], [FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429, ['Retry-After' => '6']), FakeHttpClient::json([])], $fake);

        $this->expectException(RateLimitException::class);
        $client->verifications()->find('ver_1');
    }
}
