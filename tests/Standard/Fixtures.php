<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\Assert;
use ProofAge\Sdk\Exceptions\AuthenticationException;
use ProofAge\Sdk\Exceptions\BadRequestException;
use ProofAge\Sdk\Exceptions\ConflictException;
use ProofAge\Sdk\Exceptions\NotFoundException;
use ProofAge\Sdk\Exceptions\PaymentRequiredException;
use ProofAge\Sdk\Exceptions\PermissionException;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\RateLimitException;
use ProofAge\Sdk\Exceptions\ServerException;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Exceptions\ValidationException;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;
use ProofAge\Sdk\Tests\Signing\HmacVectorsTest;

/**
 * Loads the vendored ProofAge SDK standard (tests/sdk-standard) and dispatches its cases.
 *
 * Every case has a `kind`. RUNNERS is the one dispatch table: its keys are the union of the
 * `kinds` of manifest.json minus the kinds this SDK names as skips (none), and a case whose
 * kind is not a key fails the run instead of being skipped.
 */
final class Fixtures
{
    public const ROOT = __DIR__.'/../sdk-standard';

    /** The kind the standard reserves for the "unknown kinds fail" test; no fixture uses it. */
    public const UNKNOWN_KIND = 'x.unknown-kind';

    /**
     * Kind => the test class that runs it. Each runner task adds its kinds.
     *
     * @var array<string, class-string>
     */
    public const RUNNERS = [
        'error.response' => ErrorsTest::class,
        'error.transport' => ErrorsTest::class,
        'retry.sequence' => RetryTest::class,
        'path.segment' => PathEncodingTest::class,
        'pagination.iterate' => PaginationTest::class,
        'webhook.verify' => WebhookVectorsTest::class,
        'webhook.sign' => WebhookVectorsTest::class,
        'hmac.request' => HmacVectorsTest::class,
        'hmac.multipart' => HmacVectorsTest::class,
        'hmac.timestamped' => HmacVectorsTest::class,
        'hmac.webhook' => HmacVectorsTest::class,
    ];

    /** @var array<string, int> kind => cases executed by a runner in this process */
    private static array $executed = [];

    /** A runner calls this at the start of every case it executes. */
    public static function executed(string $kind): void
    {
        self::$executed[$kind] = (self::$executed[$kind] ?? 0) + 1;
    }

    /** How many cases of the kind the vendored fixtures hold. */
    public static function countOf(string $kind): int
    {
        $count = 0;

        foreach (glob(self::ROOT.'/fixtures/*.json') ?: [] as $path) {
            foreach (self::allCases(self::load(basename($path))) as $case) {
                $count += ($case['kind'] ?? null) === $kind ? 1 : 0;
            }
        }

        return $count;
    }

    /**
     * Fails unless each kind ran exactly as many cases as the fixtures hold, so a runner whose data
     * provider was deleted or emptied cannot pass by running nothing. Runners call it from
     * tearDownAfterClass(). Skipped when the run is narrowed with --filter, --group or --testsuite.
     */
    public static function assertExecuted(string ...$kinds): void
    {
        foreach ($_SERVER['argv'] ?? [] as $argument) {
            if (preg_match('/^--(filter|group|exclude-group|testsuite|stop-on)/', (string) $argument) === 1) {
                return;
            }
        }

        foreach ($kinds as $kind) {
            $expected = self::countOf($kind);

            Assert::assertGreaterThan(0, $expected, "the fixtures hold no case of kind {$kind}");
            Assert::assertSame($expected, self::$executed[$kind] ?? 0, "the runner of {$kind} must execute every case the fixtures hold");
        }
    }

    /** @return array<string, mixed> */
    public static function load(string $file): array
    {
        $path = self::ROOT.'/fixtures/'.$file;
        $decoded = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new \UnexpectedValueException("Fixture {$file} is not a JSON object");
        }

        return $decoded;
    }

    /**
     * The cases of a fixture file of the given kinds, as `name => [case, whole file]`.
     *
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function cases(string $file, string ...$kinds): iterable
    {
        return self::casesOf(self::load($file), ...$kinds);
    }

    /**
     * The same over an already decoded file. A case of a kind that is not a key of RUNNERS throws
     * `\UnexpectedValueException("Unknown fixture kind …")`, whatever kinds were asked for.
     *
     * @param  array<string, mixed>  $file
     * @return iterable<string, array{array<string, mixed>, array<string, mixed>}>
     */
    public static function casesOf(array $file, string ...$kinds): iterable
    {
        foreach (self::allCases($file) as $case) {
            $kind = $case['kind'] ?? null;

            if (! is_string($kind) || ! array_key_exists($kind, self::RUNNERS)) {
                throw new \UnexpectedValueException('Unknown fixture kind '.json_encode($kind).' in case '.json_encode($case['name'] ?? null));
            }

            if ($kinds === [] || in_array($kind, $kinds, true)) {
                yield (string) $case['name'] => [$case, $file];
            }
        }
    }

    /**
     * @param  array<string, mixed>  $file
     * @return list<array<string, mixed>>
     */
    public static function allCases(array $file): array
    {
        if (isset($file['cases']) && is_array($file['cases'])) {
            return array_values($file['cases']);
        }

        // hmac-vectors.json keeps its cases in four arrays.
        $cases = [];

        foreach (['json', 'multipart', 'timestamped', 'webhook'] as $group) {
            foreach ($file[$group] ?? [] as $case) {
                $cases[] = $case;
            }
        }

        return $cases;
    }

    /** The class of a fixture `error_kind`. */
    public static function errorClass(string $errorKind): string
    {
        return match ($errorKind) {
            'bad_request' => BadRequestException::class,
            'authentication' => AuthenticationException::class,
            'payment_required' => PaymentRequiredException::class,
            'permission' => PermissionException::class,
            'not_found' => NotFoundException::class,
            'conflict' => ConflictException::class,
            'validation' => ValidationException::class,
            'rate_limit' => RateLimitException::class,
            'server' => ServerException::class,
            'network' => TransportException::class,
            'webhook_verification' => WebhookVerificationException::class,
            'base' => ProofAgeException::class,
            default => throw new \UnexpectedValueException("Unknown error_kind {$errorKind}"),
        };
    }

    /** The error is of the kind, descends from the base, and for `base` is the base class itself. */
    public static function assertErrorKind(\Throwable $error, string $errorKind): void
    {
        $class = self::errorClass($errorKind);

        Assert::assertInstanceOf($class, $error);
        Assert::assertInstanceOf(ProofAgeException::class, $error);

        if ($errorKind === 'base') {
            Assert::assertSame(ProofAgeException::class, $error::class);
        }
    }
}
