<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Http\Curl;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Http\Curl\CurlHttpClient;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Http\RetryPolicy;

/**
 * A certificate no trusted CA signed (cURL error 60, which is also what a PHP on Windows
 * without a CA bundle reports for every host) is local and repeats on every attempt, and the
 * request was never written: it must neither be retried nor count as possibly sent.
 */
#[Group('network-local')]
class CurlTlsErrorTest extends TestCase
{
    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> kept open: a closed pipe would end the server's output early */
    private array $pipes = [];

    private ?string $pem = null;

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 15);
            proc_close($this->process);
        }

        foreach ($this->pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if ($this->pem !== null) {
            @unlink($this->pem);
        }
    }

    private function startTlsServer(): int
    {
        if (! extension_loaded('openssl')) {
            $this->markTestSkipped('ext-openssl is needed for the test TLS server.');
        }

        $this->process = proc_open([PHP_BINARY, __DIR__.'/../../Support/tls-server.php', $this->pem = (string) tempnam(sys_get_temp_dir(), 'proofage-test-tls-')], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes);
        $line = (string) fgets($this->pipes[1]);

        if (preg_match('/^listening (\d+)/', $line, $m) !== 1) {
            $this->fail('The TLS server did not start: '.$line);
        }

        return (int) $m[1];
    }

    private function request(int $port): Request
    {
        return new Request('POST', "https://127.0.0.1:{$port}/v1/verifications", '/v1/verifications', [], null, RetryPolicy::interactive(3, 0), 10);
    }

    public function test_an_untrusted_certificate_is_neither_retryable_nor_possibly_sent(): void
    {
        $port = $this->startTlsServer();

        try {
            (new CurlHttpClient)->send($this->request($port));
            $this->fail('The self-signed certificate was trusted.');
        } catch (TransportException $e) {
            $this->assertContains($e->getCode(), [51, 60], $e->getMessage());
            $this->assertFalse($e->isRetryable());
            $this->assertFalse($e->requestMayHaveBeenSent());
        }
    }

    public function test_an_unreadable_ca_bundle_is_not_retried_either(): void
    {
        $port = $this->startTlsServer();

        try {
            (new CurlHttpClient(__DIR__.'/no-such-ca-bundle.pem'))->send($this->request($port));
            $this->fail('A missing CA bundle was ignored.');
        } catch (TransportException $e) {
            $this->assertContains($e->getCode(), [60, 77], $e->getMessage());
            $this->assertFalse($e->isRetryable());
            $this->assertFalse($e->requestMayHaveBeenSent());
            $this->assertStringContainsString('ca_bundle', $e->getMessage());
        }
    }
}
