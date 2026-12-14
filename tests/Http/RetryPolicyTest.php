<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Http\Response;
use ProofAge\Sdk\Http\RetryPolicy;
use ProofAge\Sdk\Stream\ResourceStream;

class RetryPolicyTest extends TestCase
{
    private function request(string $method = 'GET', bool $keyed = false): Request
    {
        return new Request($method, 'https://api.test.com/v1/workspace', '/v1/workspace', [], null, RetryPolicy::download(), 30, idempotencyKeyed: $keyed);
    }

    /** @param array<string, string> $headers */
    private function response(int $status, array $headers = [], ?string $errorCode = null, bool $flat = false): Response
    {
        $body = $errorCode === null ? '' : json_encode($flat ? ['code' => $errorCode, 'message' => 'x'] : ['error' => ['code' => $errorCode, 'message' => 'x']], JSON_THROW_ON_ERROR);

        return new Response($status, $headers, ResourceStream::fromString($body), $this->request());
    }

    public function test_interactive_defaults_match_the_laravel_client(): void
    {
        $policy = RetryPolicy::interactive();

        $this->assertSame(3, $policy->maxAttempts);
        $this->assertSame(1000, $policy->delayMs);
    }

    public function test_download_defaults_to_a_single_attempt(): void
    {
        $policy = RetryPolicy::download();

        $this->assertSame(1, $policy->maxAttempts);
        $this->assertSame(1000, $policy->delayMs);
    }

    public function test_attempts_are_clamped_to_at_least_one(): void
    {
        $this->assertSame(1, RetryPolicy::interactive(0)->maxAttempts);
        $this->assertSame(1, RetryPolicy::download(-2, 5)->maxAttempts);
    }

    public function test_both_policies_retry_a_transport_failure_of_a_get(): void
    {
        $refused = new TransportException('Connection refused', 7, requestMayHaveBeenSent: false);
        $timedOut = new TransportException('Operation timed out', 28);

        $this->assertTrue(RetryPolicy::interactive()->shouldRetry($this->request(), null, $refused));
        $this->assertTrue(RetryPolicy::interactive()->shouldRetry($this->request(), null, $timedOut));
        $this->assertTrue(RetryPolicy::download()->shouldRetry($this->request(), null, $refused));
        $this->assertFalse(RetryPolicy::download()->shouldRetry($this->request(), null, $timedOut), 'A download that may have started is never retried.');
    }

    public function test_a_post_is_retried_after_a_transport_failure_only_when_it_was_never_sent(): void
    {
        $policy = RetryPolicy::interactive();

        $this->assertTrue($policy->shouldRetry($this->request('POST'), null, new TransportException('Connection refused', 7, requestMayHaveBeenSent: false)));
        $this->assertFalse($policy->shouldRetry($this->request('POST'), null, new TransportException('Operation timed out', 28)), 'The server may already have acted on it.');
        $this->assertFalse($policy->shouldRetry($this->request('PATCH'), null, new TransportException('Empty reply from server', 52)));
    }

    /** @return iterable<string, array{int, array<string, string>, bool}> */
    public static function postStatuses(): iterable
    {
        yield '200' => [200, [], false];
        yield '301' => [301, [], false];
        yield '422' => [422, [], false];
        yield '429 without Retry-After' => [429, [], true];
        yield '429 with Retry-After' => [429, ['Retry-After' => '1'], true];
        yield '500' => [500, [], false];
        yield '502' => [502, [], false];
        yield '503' => [503, ['Retry-After' => '5'], false];
        yield '408' => [408, [], false];
        yield '429 with an unreadable Retry-After' => [429, ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'], true];
        yield '429 above the cap' => [429, ['Retry-After' => '61'], false];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('postStatuses')]
    public function test_a_post_is_retried_only_on_a_rate_limit(int $status, array $headers, bool $expected): void
    {
        $this->assertSame($expected, RetryPolicy::interactive()->shouldRetry($this->request('POST'), $this->response($status, $headers), null));
    }

    /** @param array<string, string> $headers */
    #[DataProvider('postStatuses')]
    public function test_a_delete_marked_not_idempotent_is_retried_as_a_post_is(int $status, array $headers, bool $expected): void
    {
        $this->assertSame($expected, RetryPolicy::interactive(idempotent: false)->shouldRetry($this->request('DELETE'), $this->response($status, $headers), null));
    }

    public function test_a_delete_marked_not_idempotent_is_retried_after_a_transport_failure_only_when_it_was_never_sent(): void
    {
        $policy = RetryPolicy::interactive(idempotent: false);

        $this->assertTrue($policy->shouldRetry($this->request('DELETE'), null, new TransportException('Connection refused', 7, requestMayHaveBeenSent: false)));
        $this->assertFalse($policy->shouldRetry($this->request('DELETE'), null, new TransportException('Operation timed out', 28)), 'The server may already have acted on it.');
    }

    public function test_a_delete_goes_by_its_method_unless_told_otherwise(): void
    {
        $this->assertFalse(RetryPolicy::interactive()->shouldRetry($this->request('DELETE'), $this->response(503), null), 'DELETE is retried as a POST is.');
        $this->assertTrue(RetryPolicy::interactive(idempotent: true)->shouldRetry($this->request('POST'), $this->response(503), null));
    }

    public function test_a_post_with_an_idempotency_key_is_retried_like_a_get(): void
    {
        $keyed = $this->request('POST', keyed: true)->withHeader('Idempotency-Key', 'order-1');
        $policy = RetryPolicy::interactive();

        $this->assertTrue($policy->shouldRetry($keyed, null, new TransportException('Operation timed out', 28)));
        $this->assertTrue($policy->shouldRetry($keyed, $this->response(500), null));
        $this->assertTrue($policy->shouldRetry($keyed, $this->response(429), null), 'A 429 without Retry-After is retried too.');
        $this->assertFalse($policy->shouldRetry($keyed, $this->response(429, [], 'REAUTH_RATE_LIMITED'), null), 'It does not clear within seconds.');
        $this->assertTrue($policy->shouldRetry($keyed, $this->response(429, [], 'RATE_LIMIT'), null));
        $this->assertFalse($policy->shouldRetry($keyed, $this->response(422), null));
        $this->assertFalse($policy->shouldRetry($keyed, $this->response(200), null));
    }

    public function test_a_header_a_middleware_added_does_not_make_a_post_retryable(): void
    {
        // The API ignores Idempotency-Key everywhere but the two creates Client marks.
        $headerOnly = $this->request('POST')->withHeader('Idempotency-Key', 'added-by-middleware');
        $policy = RetryPolicy::interactive();

        $this->assertFalse($policy->shouldRetry($headerOnly, $this->response(500), null));
        $this->assertFalse($policy->shouldRetry($headerOnly, null, new TransportException('Operation timed out', 28)));
        $this->assertFalse($policy->shouldRetry($headerOnly, $this->response(409, [], 'IDEMPOTENCY_KEY_IN_PROGRESS'), null));
    }

    public function test_a_post_without_a_key_keeps_the_post_rules(): void
    {
        $policy = RetryPolicy::interactive();
        $plain = $this->request('POST');

        $this->assertFalse($policy->shouldRetry($plain, null, new TransportException('Operation timed out', 28)));
        $this->assertFalse($policy->shouldRetry($plain, $this->response(500), null));
        $this->assertTrue($policy->shouldRetry($plain, $this->response(429), null), 'A 429 is retried with backoff on every method.');
        $this->assertFalse($policy->shouldRetry($plain, $this->response(429, ['Retry-After' => '1'], 'REAUTH_RATE_LIMITED'), null));
        $this->assertFalse($policy->shouldRetry($plain, $this->response(408), null));
        $this->assertFalse($policy->shouldRetry($plain, $this->response(409, [], 'IDEMPOTENCY_KEY_IN_PROGRESS'), null));
    }

    public function test_a_409_is_retried_only_while_the_first_request_with_the_key_is_running(): void
    {
        $keyed = $this->request('POST', keyed: true)->withHeader('Idempotency-Key', 'order-1');
        $policy = RetryPolicy::interactive();

        $this->assertTrue($policy->shouldRetry($keyed, $this->response(409, ['Retry-After' => '1'], 'IDEMPOTENCY_KEY_IN_PROGRESS'), null));
        $this->assertFalse($policy->shouldRetry($keyed, $this->response(409, [], 'IDEMPOTENCY_KEY_REUSED'), null));
        $this->assertFalse($policy->shouldRetry($keyed, $this->response(409), null));
    }

    public function test_marking_a_call_not_idempotent_wins_over_the_key(): void
    {
        $keyed = $this->request('DELETE', keyed: true)->withHeader('Idempotency-Key', 'k');

        $this->assertFalse(RetryPolicy::interactive(3, 1000, idempotent: false)->shouldRetry($keyed, $this->response(500), null));
    }

    public function test_a_retry_after_on_an_in_progress_409_is_waited_out_up_to_the_cap(): void
    {
        $policy = RetryPolicy::interactive(3, 1000);
        $keyed = $this->request('POST', keyed: true);
        $inProgress = static fn (string $retryAfter): Response => new Response(409, ['Retry-After' => $retryAfter], ResourceStream::fromString('{"error":{"code":"IDEMPOTENCY_KEY_IN_PROGRESS"}}'), new Request('POST', 'https://x', '/v1/verifications', [], null, RetryPolicy::download(), 30));

        $this->assertSame(1000, $policy->waitMs(null));
        $this->assertSame(1000, $policy->waitMs($inProgress('1')));
        $this->assertSame(3000, $policy->waitMs($inProgress('3')));
        $this->assertSame(60000, $policy->waitMs($inProgress('60')));
        $this->assertTrue($policy->shouldRetry($keyed, $inProgress('60'), null));
        $this->assertFalse($policy->shouldRetry($keyed, $inProgress('61'), null));
        $this->assertSame(1000, $policy->waitMs($inProgress('soon')));
        $this->assertSame(1000, $policy->waitMs($this->response(503, ['Retry-After' => '5'])), 'Only a 429 and the in-progress 409 wait out Retry-After.');
    }

    public function test_the_wait_for_a_rate_limit_is_its_retry_after_not_the_delay(): void
    {
        $policy = RetryPolicy::interactive(3, 5000);

        $this->assertSame(2000, $policy->waitMs($this->response(429, ['Retry-After' => '2'], 'RATE_LIMIT')), 'retry_delay is neither added nor a floor.');
        $this->assertSame(0, $policy->waitMs($this->response(429, ['Retry-After' => '0'], 'RATE_LIMIT')));
        $this->assertSame(5000, $policy->waitMs($this->response(429, [], 'RATE_LIMIT')));
        $this->assertSame(5000, $policy->waitMs($this->response(429, ['Retry-After' => '1.5'], 'RATE_LIMIT')));
    }

    public function test_a_get_is_retried_after_a_408_and_a_post_is_not(): void
    {
        $policy = RetryPolicy::interactive();

        $this->assertTrue($policy->shouldRetry($this->request('GET'), $this->response(408), null));
        $this->assertTrue($policy->shouldRetry($this->request('HEAD'), $this->response(408), null));
        $this->assertTrue($policy->shouldRetry($this->request('POST', keyed: true), $this->response(408), null));
        $this->assertFalse($policy->shouldRetry($this->request('POST'), $this->response(408), null));
        $this->assertFalse($policy->shouldRetry($this->request('GET'), $this->response(404), null));
    }

    public function test_a_rate_limit_above_the_cap_is_not_retried(): void
    {
        $policy = RetryPolicy::interactive();
        $capped = RetryPolicy::interactive(retryAfterCap: 0);

        foreach (['GET', 'POST', 'DELETE'] as $method) {
            $this->assertTrue($policy->shouldRetry($this->request($method), $this->response(429, ['Retry-After' => '60']), null), $method);
            $this->assertFalse($policy->shouldRetry($this->request($method), $this->response(429, ['Retry-After' => '61']), null), $method);
            $this->assertFalse($capped->shouldRetry($this->request($method), $this->response(429, ['Retry-After' => '1']), null), $method);
        }

        $this->assertTrue($capped->shouldRetry($this->request('GET'), $this->response(429), null), 'Without a wait there is nothing to compare with the cap.');
        $this->assertSame(0, $capped->retryAfterCap);
    }

    public function test_an_unreadable_retry_after_is_treated_as_absent(): void
    {
        $policy = RetryPolicy::interactive();

        foreach (['Wed, 21 Oct 2026 07:28:00 GMT', '1.5', '-1', '99999999999999999999', ''] as $header) {
            $get = $this->response(429, ['Retry-After' => $header], 'RATE_LIMIT');

            $this->assertTrue($policy->shouldRetry($this->request('GET'), $get, null), "GET {$header}");
            $this->assertSame(1000, $policy->waitMs($get), "GET {$header}");
            $this->assertTrue($policy->shouldRetry($this->request('POST'), $get, null), "POST {$header} is a backoff retry");
        }
    }

    public function test_reauth_rate_limited_is_never_retried_whatever_the_header(): void
    {
        $policy = RetryPolicy::interactive();

        foreach (['GET', 'POST'] as $method) {
            $this->assertFalse($policy->shouldRetry($this->request($method), $this->response(429, [], 'REAUTH_RATE_LIMITED'), null));
            $this->assertFalse($policy->shouldRetry($this->request($method), $this->response(429, ['Retry-After' => '2'], 'REAUTH_RATE_LIMITED'), null));
        }
    }

    public function test_the_error_code_is_read_from_error_code_else_from_the_flat_code(): void
    {
        $policy = RetryPolicy::interactive();
        $keyed = $this->request('POST', keyed: true);

        $this->assertFalse($policy->shouldRetry($this->request('GET'), $this->response(429, [], 'REAUTH_RATE_LIMITED', flat: true), null));
        $this->assertTrue($policy->shouldRetry($keyed, $this->response(409, ['Retry-After' => '1'], 'IDEMPOTENCY_KEY_IN_PROGRESS', flat: true), null));
        $this->assertSame(3000, $policy->waitMs($this->response(409, ['Retry-After' => '3'], 'IDEMPOTENCY_KEY_IN_PROGRESS', flat: true)));
        $this->assertSame(RetryPolicy::errorCode($this->response(409, [], 'X', flat: true)), 'X');
        $this->assertSame(RetryPolicy::errorCode($this->response(409, [], 'Y')), 'Y');
        $this->assertNull(RetryPolicy::errorCode($this->response(500)));
    }

    public function test_a_policy_built_with_three_arguments_still_works(): void
    {
        $policy = new RetryPolicy(3, 1000, static fn (): bool => true);

        $this->assertSame(60, $policy->retryAfterCap);
        $this->assertTrue($policy->shouldRetry($this->request(), null, null));
    }

    public function test_idempotent_methods(): void
    {
        foreach (['GET', 'get', 'HEAD'] as $method) {
            $this->assertTrue(RetryPolicy::isIdempotent($method), $method);
        }

        foreach (['POST', 'PATCH', 'DELETE', 'PUT', 'OPTIONS'] as $method) {
            $this->assertFalse(RetryPolicy::isIdempotent($method), $method);
        }
    }

    /** @return iterable<string, array{int, bool}> */
    public static function interactiveStatuses(): iterable
    {
        // ProofAgeClient::newHttpRequest(): 4xx only when 429; everything else non-2xx falls through to true.
        yield '200' => [200, false];
        yield '204' => [204, false];
        yield '301' => [301, true];
        yield '400' => [400, false];
        yield '401' => [401, false];
        yield '404' => [404, false];
        yield '408' => [408, true];
        yield '422' => [422, false];
        yield '429' => [429, true];
        yield '500' => [500, true];
        yield '502' => [502, true];
        yield '503' => [503, true];
    }

    #[DataProvider('interactiveStatuses')]
    public function test_interactive_decides_per_status(int $status, bool $expected): void
    {
        $this->assertSame($expected, RetryPolicy::interactive()->shouldRetry($this->request(), $this->response($status), null));
    }

    /** @return iterable<string, array{int}> */
    public static function downloadStatuses(): iterable
    {
        foreach ([200, 301, 401, 429, 500, 503] as $status) {
            yield (string) $status => [$status];
        }
    }

    #[DataProvider('downloadStatuses')]
    public function test_download_never_retries_an_http_status(int $status): void
    {
        $this->assertFalse(RetryPolicy::download(5)->shouldRetry($this->request(), $this->response($status), null));
    }

    public function test_a_custom_decider_is_called_with_request_response_and_error(): void
    {
        $seen = [];
        $policy = new RetryPolicy(2, 0, function (Request $request, ?Response $response, ?TransportException $error) use (&$seen): bool {
            $seen[] = [$request, $response, $error];

            return true;
        });

        $request = $this->request();
        $response = $this->response(500);

        $this->assertTrue($policy->shouldRetry($request, $response, null));
        $this->assertSame([[$request, $response, null]], $seen);
    }
}
