<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Http\Psr18;

use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Http\Psr18\Psr18HttpClient;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Http\RetryPolicy;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamInterface;

/** STANDARD section 4: a failure while a download stream is being read is the network kind, with its cause. */
class Psr18StreamFailureTest extends TestCase
{
    private function transport(): Psr18HttpClient
    {
        $cause = new \RuntimeException('connection reset mid-body');
        $body = FnStream::decorate(Utils::streamFor('partial'), [
            'eof' => static fn (): bool => false,
            'read' => static function () use ($cause): never {
                throw $cause;
            },
        ]);
        $client = new class($body) implements ClientInterface
        {
            public function __construct(private readonly StreamInterface $body) {}

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new PsrResponse(200, [], $this->body);
            }
        };
        $factory = new HttpFactory;

        return new Psr18HttpClient($client, $factory, $factory);
    }

    private function request(?string $sink, bool $stream): Request
    {
        return new Request('GET', 'https://api.test.com/v1/verifications/v/media/m', '/v1/verifications/v/media/m', [], null, RetryPolicy::download(), 5, $sink, $stream);
    }

    public function test_a_read_failure_while_streaming_to_a_file_is_the_network_kind_with_its_cause(): void
    {
        $sink = sys_get_temp_dir().'/proofage-sink-'.bin2hex(random_bytes(4));

        try {
            $this->transport()->send($this->request($sink, false));
            $this->fail('Expected a TransportException.');
        } catch (TransportException $e) {
            $this->assertSame('connection reset mid-body', $e->getPrevious()?->getMessage());
        } finally {
            @unlink($sink);
        }
    }

    public function test_a_read_failure_while_buffering_a_download_without_a_file_is_the_network_kind_with_its_cause(): void
    {
        try {
            $this->transport()->send($this->request(null, true));
            $this->fail('Expected a TransportException.');
        } catch (TransportException $e) {
            $this->assertSame('connection reset mid-body', $e->getPrevious()?->getMessage());
            $this->assertTrue($e->requestMayHaveBeenSent());
        }
    }

    public function test_a_download_that_reads_fine_is_unchanged(): void
    {
        $client = new class implements ClientInterface
        {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new PsrResponse(200, ['Content-Type' => 'image/png'], 'bytes-of-an-image');
            }
        };
        $factory = new HttpFactory;
        $response = (new Psr18HttpClient($client, $factory, $factory))->send($this->request(null, true));

        $this->assertSame('bytes-of-an-image', $response->body());
        $this->assertSame('bytes-of-an-image', $response->body(), 'the body can be read again');
    }
}
