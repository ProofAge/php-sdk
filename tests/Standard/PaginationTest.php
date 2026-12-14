<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Http\Response;
use ProofAge\Sdk\Testing\FakeHttpClient;

/** Runs pagination.json against VerificationResource::iterate(). */
class PaginationTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function iterations(): iterable
    {
        return Fixtures::cases('pagination.json', 'pagination.iterate');
    }

    /**
     * @param  array<string, mixed>  $case
     * @param  array<string, mixed>  $file
     */
    #[DataProvider('iterations')]
    public function test_the_iterator_follows_next_cursor(array $case, array $file): void
    {
        $answers = array_map(static fn (array $page): Response => FakeHttpClient::json([
            'data' => array_map(static fn (string $id): array => ['id' => $id] + $file['item_template'], $page['ids']),
            'next_cursor' => $page['next_cursor'],
        ]), $case['pages']);
        $fake = new FakeHttpClient(['*' => $answers]);
        $client = new Client(['api_key' => 'k', 'secret_key' => 's', 'retry_attempts' => 1], $fake);

        $params = $case['params'];

        if (isset($params['limit'])) {
            $params['limit'] = (int) $params['limit'];
        }

        $iterator = $client->verifications()->iterate($params);
        $fake->assertNothingSent();

        $ids = [];

        foreach ($iterator as $verification) {
            $ids[] = $verification['id'];

            if ($case['take'] !== null && count($ids) >= $case['take']) {
                break;
            }
        }

        $this->assertSame($case['expect']['ids'], $ids);
        $this->assertCount(count($case['expect']['queries']), $fake->sent());

        foreach ($fake->sent() as $index => $request) {
            $actual = self::decodedQuery($request);
            $expected = $case['expect']['queries'][$index];
            ksort($actual);
            ksort($expected);

            $this->assertSame($expected, $actual, "query of request {$index}");
        }
    }

    public function test_the_keys_are_consecutive_integers_across_pages(): void
    {
        $fake = new FakeHttpClient(['*' => [
            FakeHttpClient::json(['data' => [['id' => 'a'], ['id' => 'b']], 'next_cursor' => 'c1']),
            FakeHttpClient::json(['data' => [['id' => 'c']], 'next_cursor' => null]),
        ]]);
        $client = new Client(['api_key' => 'k', 'secret_key' => 's'], $fake);

        $this->assertSame([0 => 'a', 1 => 'b', 2 => 'c'], array_map(static fn (array $v): string => $v['id'], iterator_to_array($client->verifications()->iterate())));
    }

    public function test_an_empty_page_with_a_cursor_is_followed(): void
    {
        $fake = new FakeHttpClient(['*' => [
            FakeHttpClient::json(['data' => [], 'next_cursor' => 'c1']),
            FakeHttpClient::json(['data' => [['id' => 'a']], 'next_cursor' => null]),
        ]]);
        $client = new Client(['api_key' => 'k', 'secret_key' => 's'], $fake);

        $this->assertCount(1, iterator_to_array($client->verifications()->iterate()));
        $fake->assertSentCount(2);
    }

    public function test_a_cursor_answered_back_ends_the_iteration(): void
    {
        $fake = new FakeHttpClient(['*' => [
            FakeHttpClient::json(['data' => [['id' => 'a']], 'next_cursor' => 'c1']),
            FakeHttpClient::json(['data' => [['id' => 'b']], 'next_cursor' => 'c1']),
            FakeHttpClient::json(['data' => [['id' => 'never']], 'next_cursor' => null]),
        ]]);
        $client = new Client(['api_key' => 'k', 'secret_key' => 's'], $fake);

        $this->assertCount(2, iterator_to_array($client->verifications()->iterate()));
        $fake->assertSentCount(2);
    }

    /** @return array<string, string> percent-decoded; `+` stays a plus (this is not form decoding) */
    private static function decodedQuery(Request $request): array
    {
        $query = (string) parse_url($request->url, PHP_URL_QUERY);
        $decoded = [];

        foreach ($query === '' ? [] : explode('&', $query) as $pair) {
            [$name, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $decoded[rawurldecode($name)] = rawurldecode($value);
        }

        return $decoded;
    }
}
