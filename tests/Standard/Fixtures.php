<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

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
    public const RUNNERS = [];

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
    private static function allCases(array $file): array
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
}
