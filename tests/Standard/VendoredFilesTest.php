<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Standard;

use PHPUnit\Framework\TestCase;

class VendoredFilesTest extends TestCase
{
    private const SYNC_SCRIPT = __DIR__.'/../../scripts/sync-standard.php';

    /** @var list<string> */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $dir) {
            self::removeTree($dir);
        }

        parent::tearDown();
    }

    /** @return array{standard: string, files: array<string, array{sha256: string, kinds?: list<string>}>} */
    private static function manifest(): array
    {
        return json_decode((string) file_get_contents(Fixtures::ROOT.'/manifest.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_every_vendored_file_has_the_sha256_the_manifest_states(): void
    {
        $manifest = self::manifest();

        $this->assertNotEmpty($manifest['files']);

        foreach ($manifest['files'] as $path => $entry) {
            $this->assertFileExists(Fixtures::ROOT.'/'.$path);
            $this->assertSame($entry['sha256'], hash_file('sha256', Fixtures::ROOT.'/'.$path), "{$path} differs from the manifest");
        }
    }

    public function test_no_file_is_vendored_that_the_manifest_does_not_list(): void
    {
        $listed = array_keys(self::manifest()['files']);
        $found = [];

        foreach (['fixtures' => 'json', 'schemas' => 'json', 'shared' => 'md'] as $dir => $extension) {
            foreach (glob(Fixtures::ROOT.'/'.$dir.'/*.'.$extension) ?: [] as $file) {
                $found[] = $dir.'/'.basename($file);
            }
        }

        $found[] = 'manifest.json';
        $listed[] = 'manifest.json';

        sort($found);
        sort($listed);

        $this->assertSame($listed, $found);
    }

    public function test_the_manifest_has_the_shape_its_schema_requires(): void
    {
        $manifest = self::manifest();
        $schema = json_decode((string) file_get_contents(Fixtures::ROOT.'/schemas/manifest.schema.json'), true, 512, JSON_THROW_ON_ERROR);

        // No JSON Schema library is a dependency of this SDK, so the schema's few constraints are checked by hand.
        $this->assertSame(['standard', 'files'], $schema['required']);
        $this->assertSame([], array_diff(array_keys($manifest), array_keys($schema['properties'])));
        $this->assertIsString($manifest['standard']);
        $this->assertMatchesRegularExpression('/'.$schema['properties']['standard']['pattern'].'/', $manifest['standard']);
        $this->assertIsArray($manifest['files']);

        foreach ($manifest['files'] as $path => $entry) {
            $this->assertIsArray($entry, "{$path}: an entry is an object");
            $this->assertSame([], array_diff(array_keys($entry), ['sha256', 'kinds']), "{$path}: unexpected key");
            $this->assertIsString($entry['sha256'] ?? null, "{$path}: sha256 is a string");
            $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $entry['sha256']);

            if (array_key_exists('kinds', $entry)) {
                $this->assertIsArray($entry['kinds'], "{$path}: kinds is a list");
                $this->assertTrue(array_is_list($entry['kinds']), "{$path}: kinds is a list");
            }

            foreach ($entry['kinds'] ?? [] as $kind) {
                $this->assertIsString($kind);
                $this->assertNotSame('', $kind);
            }
        }
    }

    public function test_a_manifest_path_outside_fixtures_and_shared_is_refused_and_nothing_is_written(): void
    {
        foreach (['../x.json', 'fixtures/../x.json', '/etc/x.json', 'docs/x.json', 'fixtures/sub/x.json'] as $bad) {
            $repo = $this->scratchRepo();
            $source = $this->scratchSource(static function (array $manifest) use ($bad): array {
                $manifest['files'][$bad] = ['sha256' => str_repeat('a', 64)];

                return $manifest;
            });

            [$exit, $stderr] = $this->runSync($repo, $source);

            $this->assertSame(1, $exit, "{$bad} was not refused");
            $this->assertStringContainsString($bad, $stderr);
            $this->assertSame([], glob($repo.'/tests/sdk-standard/*') ?: [], 'something was written');
        }
    }

    public function test_a_manifest_entry_of_the_wrong_type_is_refused_and_nothing_is_written(): void
    {
        $mutations = [
            'kinds is a string' => static function (array $manifest): array {
                $manifest['files']['shared/errors.md']['kinds'] = 'webhook.verify';

                return $manifest;
            },
            'kinds holds a number' => static function (array $manifest): array {
                $manifest['files']['shared/errors.md']['kinds'] = [7];

                return $manifest;
            },
            'an entry is a string' => static function (array $manifest): array {
                $manifest['files']['shared/errors.md'] = 'x';

                return $manifest;
            },
            'files is a list' => static function (array $manifest): array {
                $manifest['files'] = [];

                return $manifest;
            },
        ];

        foreach ($mutations as $name => $mutate) {
            $repo = $this->scratchRepo();
            [$exit] = $this->runSync($repo, $this->scratchSource($mutate));

            $this->assertSame(1, $exit, $name);
            $this->assertSame([], glob($repo.'/tests/sdk-standard/*') ?: [], $name);
        }
    }

    public function test_one_wrong_sha256_writes_nothing(): void
    {
        $repo = $this->scratchRepo();
        $source = $this->scratchSource(static function (array $manifest): array {
            $manifest['files']['shared/errors.md']['sha256'] = str_repeat('0', 64);

            return $manifest;
        });

        [$exit, $stderr] = $this->runSync($repo, $source);

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('shared/errors.md', $stderr);
        $this->assertSame([], glob($repo.'/tests/sdk-standard/*') ?: []);
        $this->assertFileDoesNotExist($repo.'/resources/hmac-vectors.json');
    }

    public function test_a_good_source_is_vendored_byte_for_byte_and_stale_files_are_removed(): void
    {
        $repo = $this->scratchRepo();
        mkdir($repo.'/tests/sdk-standard/fixtures', 0777, true);
        file_put_contents($repo.'/tests/sdk-standard/fixtures/old.json', '{}');
        $source = $this->scratchSource(null);

        [$exit] = $this->runSync($repo, $source);

        $this->assertSame(0, $exit);
        $this->assertFileDoesNotExist($repo.'/tests/sdk-standard/fixtures/old.json');

        foreach (array_keys(self::manifest()['files']) as $path) {
            $this->assertFileEquals(Fixtures::ROOT.'/'.$path, $repo.'/tests/sdk-standard/'.$path);
        }

        $this->assertFileEquals(Fixtures::ROOT.'/manifest.json', $repo.'/tests/sdk-standard/manifest.json');
        $this->assertFileEquals(Fixtures::ROOT.'/fixtures/hmac-vectors.json', $repo.'/resources/hmac-vectors.json');
    }

    public function test_the_shipped_hmac_vectors_are_the_vendored_ones(): void
    {
        $this->assertFileEquals(Fixtures::ROOT.'/fixtures/hmac-vectors.json', dirname(__DIR__, 2).'/resources/hmac-vectors.json');
    }

    public function test_the_bundled_spec_carries_x_proofage(): void
    {
        $spec = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/openapi.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertNotEmpty($spec['x-proofage']['reasons'] ?? []);
        $this->assertNotEmpty($spec['x-proofage']['statuses'] ?? []);
    }

    public function test_an_unknown_kind_is_refused(): void
    {
        $file = ['version' => 1, 'cases' => [['kind' => Fixtures::UNKNOWN_KIND, 'name' => 'unknown kind']]];

        $this->expectException(\UnexpectedValueException::class);
        $this->expectExceptionMessage('Unknown fixture kind');

        iterator_to_array(Fixtures::casesOf($file));
    }

    public function test_an_unknown_kind_is_refused_even_when_other_kinds_are_asked_for(): void
    {
        $file = ['version' => 1, 'cases' => [['kind' => Fixtures::UNKNOWN_KIND, 'name' => 'unknown kind']]];

        $this->expectException(\UnexpectedValueException::class);

        iterator_to_array(Fixtures::casesOf($file, 'hmac.request'));
    }

    /** A temporary copy of the repository layout the sync script writes into: its own scripts/ directory, empty tests/ and resources/. */
    private function scratchRepo(): string
    {
        $repo = $this->scratchDir();
        mkdir($repo.'/scripts');
        mkdir($repo.'/tests');
        mkdir($repo.'/resources');
        copy(self::SYNC_SCRIPT, $repo.'/scripts/sync-standard.php');

        return $repo;
    }

    /**
     * A copy of the vendored standard, with the manifest changed by $mutate (null leaves it as it is).
     *
     * @param  (callable(array<string, mixed>): array<string, mixed>)|null  $mutate
     */
    private function scratchSource(?callable $mutate): string
    {
        $source = $this->scratchDir();

        foreach (array_keys(self::manifest()['files']) as $path) {
            @mkdir(dirname($source.'/'.$path), 0777, true);
            copy(Fixtures::ROOT.'/'.$path, $source.'/'.$path);
        }

        copy(Fixtures::ROOT.'/manifest.json', $source.'/manifest.json');

        if ($mutate !== null) {
            file_put_contents($source.'/manifest.json', json_encode($mutate(self::manifest()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        return $source;
    }

    /** @return array{int, string} exit code and stderr */
    private function runSync(string $repo, string $source): array
    {
        $process = proc_open(
            [PHP_BINARY, $repo.'/scripts/sync-standard.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $repo,
            ['PROOFAGE_STANDARD_SRC' => $source, 'PATH' => (string) getenv('PATH')],
        );
        $this->assertIsResource($process);

        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);

        return [proc_close($process), $stderr];
    }

    private function scratchDir(): string
    {
        $dir = sys_get_temp_dir().'/proofage-sync-'.bin2hex(random_bytes(6));
        mkdir($dir);
        $this->cleanup[] = $dir;

        return $dir;
    }

    private static function removeTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() && ! $item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($dir);
    }
}
