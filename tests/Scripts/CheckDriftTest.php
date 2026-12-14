<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Scripts;

use PHPUnit\Framework\TestCase;

class CheckDriftTest extends TestCase
{
    private const ROOT = __DIR__.'/../..';

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            exec('rm -rf '.escapeshellarg($dir));
        }

        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $env
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function drift(array $env): array
    {
        $env += ['PROOFAGE_OPENAPI_SRC' => self::ROOT.'/resources/openapi.json', 'PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')];
        $process = proc_open([PHP_BINARY, self::ROOT.'/scripts/check-drift.php'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, self::ROOT, $env);
        $this->assertIsResource($process);

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stdout, $stderr];
    }

    private function scratch(): string
    {
        $dir = sys_get_temp_dir().'/proofage-drift-'.bin2hex(random_bytes(5));
        mkdir($dir);
        $this->cleanup[] = $dir;

        return $dir;
    }

    /** @param list<string> $tags */
    private function repoWithTags(array $tags): string
    {
        $repo = $this->scratch();
        $git = 'git -C '.escapeshellarg($repo).' -c user.email=t@t -c user.name=t';
        exec("git init -q {$repo} && {$git} commit -q --allow-empty -m x");

        foreach ($tags as $tag) {
            exec("{$git} tag {$tag}");
        }

        return $repo;
    }

    public function test_no_tag_yet_skips_the_manifest_comparison_and_exits_0(): void
    {
        [$exit, $stdout] = $this->drift(['PROOFAGE_STANDARD_REPO' => $this->repoWithTags([])]);

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('No released standard tag yet', $stdout);
    }

    public function test_a_missing_repository_exits_2_with_gits_reason(): void
    {
        [$exit, , $stderr] = $this->drift(['PROOFAGE_STANDARD_REPO' => $this->scratch().'/does-not-exist']);

        $this->assertSame(2, $exit);
        $this->assertStringContainsString('Could not list the tags', $stderr);
        $this->assertMatchesRegularExpression('/fatal|does not appear|not a git repository/i', $stderr, 'git\'s own reason is kept');
    }

    public function test_the_highest_numeric_tag_is_compared_not_the_alphabetical_one(): void
    {
        $raw = $this->scratch();
        mkdir($raw.'/v10');
        copy(self::ROOT.'/tests/sdk-standard/manifest.json', $raw.'/v10/manifest.json');
        mkdir($raw.'/v9');
        file_put_contents($raw.'/v9/manifest.json', '{"standard":"9","files":{}}');

        [$exit, $stdout] = $this->drift(['PROOFAGE_STANDARD_REPO' => $this->repoWithTags(['v9', 'v10', 'v2']), 'PROOFAGE_STANDARD_RAW' => $raw]);

        $this->assertStringContainsString('Latest released standard: v10', $stdout);
        $this->assertSame(0, $exit, 'v10 holds the vendored manifest, v9 does not');
    }

    public function test_a_manifest_that_differs_from_the_latest_tag_exits_1_and_names_the_fix(): void
    {
        $raw = $this->scratch();
        mkdir($raw.'/v3');
        file_put_contents($raw.'/v3/manifest.json', '{"standard":"3","files":{}}');

        [$exit, , $stderr] = $this->drift(['PROOFAGE_STANDARD_REPO' => $this->repoWithTags(['v3']), 'PROOFAGE_STANDARD_RAW' => $raw]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('tests/sdk-standard/manifest.json', $stderr);
        $this->assertStringContainsString('composer run sync-standard', $stderr);
    }

    public function test_a_spec_that_differs_exits_1_and_names_the_file(): void
    {
        $spec = $this->scratch().'/spec.json';
        file_put_contents($spec, (string) file_get_contents(self::ROOT.'/resources/openapi.json').' ');

        [$exit, , $stderr] = $this->drift(['PROOFAGE_OPENAPI_SRC' => $spec, 'PROOFAGE_STANDARD_REPO' => $this->repoWithTags([])]);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('resources/openapi.json', $stderr);
    }
}
