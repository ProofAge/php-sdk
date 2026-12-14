<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;

class DeclarationTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    /** @return array{standard: string, files: array<string, array{sha256: string, kinds?: list<string>}>} */
    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(Fixtures::ROOT.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /** Named skips of SHOULD features; this SDK implements every kind, so none. */
    private const NAMED_SKIPS = [];

    public function test_the_dispatch_table_is_the_manifest_kinds_minus_the_named_skips(): void
    {
        $kinds = [];

        foreach (self::manifest()['files'] as $entry) {
            array_push($kinds, ...($entry['kinds'] ?? []));
        }

        $expected = array_values(array_diff($kinds, self::NAMED_SKIPS));
        $actual = array_keys(Fixtures::RUNNERS);
        sort($expected);
        sort($actual);

        $this->assertSame($expected, $actual);

        foreach (Fixtures::RUNNERS as $kind => $class) {
            $this->assertTrue(class_exists($class), "the runner of {$kind}");
        }

        $this->assertArrayNotHasKey(Fixtures::UNKNOWN_KIND, Fixtures::RUNNERS);
    }

    public function test_agents_md_carries_each_shared_file_verbatim(): void
    {
        $agents = (string) file_get_contents(self::ROOT.'/AGENTS.md');

        foreach (['shared/webhooks.md', 'shared/errors.md'] as $path) {
            $text = rtrim((string) file_get_contents(Fixtures::ROOT.'/'.$path), "\n");

            $this->assertNotSame('', $text);
            $this->assertStringContainsString($text, $agents, "AGENTS.md lacks {$path}");
        }
    }

    public function test_readme_and_agents_md_declare_the_vendored_standard_version(): void
    {
        $version = self::manifest()['standard'];

        foreach (['README.md', 'AGENTS.md'] as $file) {
            $this->assertSame(1, preg_match('/Implements ProofAge SDK standard v(\d+)/', (string) file_get_contents(self::ROOT.'/'.$file), $matches), $file);
            $this->assertSame($version, $matches[1], $file);
            $this->assertStringContainsString("https://github.com/ProofAge/sdk-standard/tree/v{$version}", (string) file_get_contents(self::ROOT.'/'.$file));
        }

        $this->assertSame($version, Client::STANDARD_VERSION);
    }

    public function test_the_readme_states_the_php_floor_of_composer_json(): void
    {
        $composer = json_decode((string) file_get_contents(self::ROOT.'/composer.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('^8.1', $composer['require']['php']);
        $this->assertStringContainsString('php '.$composer['require']['php'], (string) file_get_contents(self::ROOT.'/README.md'));
    }

    public function test_agents_md_lists_no_skipped_kind_because_none_is_skipped(): void
    {
        $this->assertSame([], self::NAMED_SKIPS);
        $this->assertStringContainsString('pagination.iterate', (string) file_get_contents(self::ROOT.'/AGENTS.md'));
    }
}
