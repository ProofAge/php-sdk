<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Scripts;

use PHPUnit\Framework\TestCase;

/** `composer run sync-spec` runs scripts/sync-all.php: nothing is written unless every source is fetched and verified. */
class SyncAllTest extends TestCase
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

    private function scratch(): string
    {
        $dir = sys_get_temp_dir().'/proofage-syncall-'.bin2hex(random_bytes(5));
        mkdir($dir);
        $this->cleanup[] = $dir;

        return $dir;
    }

    /** A repository layout with the four scripts, an old spec and old enums. */
    private function repo(): string
    {
        $repo = $this->scratch();
        mkdir($repo.'/scripts');
        mkdir($repo.'/resources');
        mkdir($repo.'/src/Enums', 0777, true);

        foreach (['sync-all', 'sync-spec', 'sync-standard', 'generate-facts'] as $script) {
            copy(self::ROOT."/scripts/{$script}.php", $repo."/scripts/{$script}.php");
        }

        file_put_contents($repo.'/resources/openapi.json', '{"old":true}');
        file_put_contents($repo.'/src/Enums/VerificationReason.php', '<?php // old');

        return $repo;
    }

    private function standard(bool $broken): string
    {
        $source = $this->scratch();
        exec('cp -R '.escapeshellarg(self::ROOT.'/tests/sdk-standard/.').' '.escapeshellarg($source));

        if ($broken) {
            file_put_contents($source.'/shared/errors.md', 'tampered');
        }

        return $source;
    }

    /** @return array{int, string} */
    private function sync(string $repo, string $spec, string $standard): array
    {
        $process = proc_open(
            [PHP_BINARY, $repo.'/scripts/sync-all.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $repo,
            ['PROOFAGE_OPENAPI_SRC' => $spec, 'PROOFAGE_STANDARD_SRC' => $standard, 'PATH' => (string) getenv('PATH')],
        );
        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);

        return [proc_close($process), (string) $output];
    }

    public function test_a_failing_standard_fetch_leaves_the_tree_untouched(): void
    {
        $repo = $this->repo();

        [$exit, $output] = $this->sync($repo, self::ROOT.'/resources/openapi.json', $this->standard(broken: true));

        $this->assertNotSame(0, $exit, $output);
        $this->assertSame('{"old":true}', file_get_contents($repo.'/resources/openapi.json'), 'the spec must not be replaced');
        $this->assertSame('<?php // old', file_get_contents($repo.'/src/Enums/VerificationReason.php'));
        $this->assertDirectoryDoesNotExist($repo.'/tests');
    }

    public function test_an_unreadable_standard_source_leaves_the_tree_untouched(): void
    {
        $repo = $this->repo();

        [$exit] = $this->sync($repo, self::ROOT.'/resources/openapi.json', $this->scratch().'/missing');

        $this->assertNotSame(0, $exit);
        $this->assertSame('{"old":true}', file_get_contents($repo.'/resources/openapi.json'));
    }

    public function test_a_spec_without_x_proofage_is_refused_and_nothing_is_written(): void
    {
        $repo = $this->repo();
        $spec = $this->scratch().'/spec.json';
        file_put_contents($spec, '{"openapi":"3.1.0","paths":{}}');

        [$exit, $output] = $this->sync($repo, $spec, $this->standard(broken: false));

        $this->assertNotSame(0, $exit);
        $this->assertStringContainsString('x-proofage', $output);
        $this->assertSame('{"old":true}', file_get_contents($repo.'/resources/openapi.json'));
        $this->assertDirectoryDoesNotExist($repo.'/tests');
    }

    public function test_a_good_run_writes_the_spec_the_standard_and_matching_enums(): void
    {
        $repo = $this->repo();

        [$exit, $output] = $this->sync($repo, self::ROOT.'/resources/openapi.json', $this->standard(broken: false));

        $this->assertSame(0, $exit, $output);
        $this->assertFileEquals(self::ROOT.'/resources/openapi.json', $repo.'/resources/openapi.json');
        $this->assertFileEquals(self::ROOT.'/tests/sdk-standard/manifest.json', $repo.'/tests/sdk-standard/manifest.json');
        $this->assertFileEquals(self::ROOT.'/src/Enums/VerificationReason.php', $repo.'/src/Enums/VerificationReason.php');
        $this->assertFileEquals(self::ROOT.'/src/Enums/VerificationStatus.php', $repo.'/src/Enums/VerificationStatus.php');
    }
}
