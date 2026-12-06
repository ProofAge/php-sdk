<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Runtime;

use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Exceptions\ProofAgeException;

/**
 * What the SDK may assume about the PHP it runs on. composer.json requires ext-curl and ext-json
 * and nothing else, and customers run Alpine PHP without ext-ctype, 32-bit builds and hosts that
 * disable curl_exec(). runtimes/run.sh proves each on its real environment; these keep the cheap
 * half in the unit suite.
 */
class RuntimeAssumptionsTest extends TestCase
{
    public function test_the_sources_call_no_function_of_an_extension_composer_json_does_not_require(): void
    {
        $composer = json_decode((string) file_get_contents(__DIR__.'/../../composer.json'), true, 512, JSON_THROW_ON_ERROR);
        $required = array_map(static fn (string $name): string => substr($name, 4), array_filter(array_keys($composer['require']), static fn (string $name): bool => str_starts_with($name, 'ext-')));
        $core = ['core', 'standard', 'spl', 'pcre', 'hash', 'date', 'random', 'json'];

        $offenders = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(__DIR__.'/../../src'));

        foreach ($iterator as $file) {
            if (! $file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $tokens = token_get_all((string) file_get_contents($file->getPathname()));
            $functions = [];

            foreach ($tokens as $i => $token) {
                if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                    continue;
                }

                $previous = $this->significant($tokens, $i, -1);
                $next = $this->significant($tokens, $i, 1);

                // A call to a global function: followed by "(", not a method, a static call, a
                // declaration, a `new` or a namespaced name.
                if ($next === '(' && ! in_array($previous, ['->', '?->', '::', '\\'], true) && ! (is_array($previous) && in_array($previous[0], [T_FUNCTION, T_NEW, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NS_SEPARATOR], true))) {
                    $functions[] = strtolower(ltrim($token[1], '\\'));
                }
            }

            foreach (array_unique($functions) as $function) {
                if (! function_exists($function)) {
                    continue;
                }

                $extension = strtolower((string) (new \ReflectionFunction($function))->getExtensionName());

                if ($extension !== '' && ! in_array($extension, [...$core, ...$required], true)) {
                    $offenders[] = "{$function}() ({$extension}) in {$file->getFilename()}";
                }
            }
        }

        $this->assertSame([], $offenders, 'An optional extension is used; guard it or replace it.');
    }

    /** @param list<array{int, string, int}|string> $tokens */
    private function significant(array $tokens, int $from, int $step): mixed
    {
        for ($i = $from + $step; isset($tokens[$i]); $i += $step) {
            if (is_array($tokens[$i]) && in_array($tokens[$i][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            return $tokens[$i];
        }

        return null;
    }

    public function test_a_php_without_curl_exec_gets_a_configuration_error_that_names_the_psr18_transport(): void
    {
        $script = 'require '.var_export(__DIR__.'/../../vendor/autoload.php', true).';'
            .'try { new ProofAge\Sdk\Client(["api_key" => "k", "secret_key" => "s"]); echo "BUILT"; }'
            .'catch (ProofAge\Sdk\Exceptions\ProofAgeException $e) { echo get_class($e), "|", $e->getMessage(); }';

        $output = (string) shell_exec(escapeshellarg(PHP_BINARY).' -d disable_functions=curl_exec -r '.escapeshellarg($script).' 2>&1');

        $this->assertStringStartsWith(ProofAgeException::class.'|', $output, $output);
        $this->assertStringContainsString('Psr18HttpClient', $output);
        $this->assertStringContainsString('curl_exec', $output);
    }

    public function test_a_ca_bundle_that_does_not_exist_is_a_configuration_error(): void
    {
        $this->expectException(ProofAgeException::class);
        $this->expectExceptionMessage('ca_bundle');

        new Client(['api_key' => 'k', 'secret_key' => 's', 'ca_bundle' => __DIR__.'/nope.pem']);
    }

    public function test_an_existing_ca_bundle_is_accepted(): void
    {
        $this->assertInstanceOf(Client::class, new Client(['api_key' => 'k', 'secret_key' => 's', 'ca_bundle' => __FILE__]));
    }
}
