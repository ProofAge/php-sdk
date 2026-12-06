<?php

declare(strict_types=1);

/*
 * One scenario every runtime target runs against the installed SDK, the way a customer
 * project loads it (the packed dist under vendor/, not the sources).
 *
 *   php smoke.php <base-url> [--no-curl] [--tls]
 *
 * It talks to runtimes/stand-in.mjs, which re-checks every signature with its own code
 * (Node's crypto, not the SDK's), so a runtime whose crypto, integers or multipart encoding
 * go wrong is refused with 401 exactly as production would refuse it. Prints one JSON report
 * line; runtimes/check-report.mjs turns it into the verdict.
 *
 *   --no-curl  curl_exec is unavailable: the default client must refuse with a clear
 *              configuration error, and Psr18HttpClient (Guzzle) must carry the same scenario
 *   --tls      also sends one request over HTTPS to the real API with throwaway keys and
 *              expects its 401: proves the runtime finds a CA bundle
 */

require __DIR__.'/vendor/autoload.php';

use GuzzleHttp\Psr7\HttpFactory;
use ProofAge\Sdk\Client;
use ProofAge\Sdk\Exceptions\AuthenticationException;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;
use ProofAge\Sdk\Http\Body\FilePart;
use ProofAge\Sdk\Http\Psr18\Psr18HttpClient;
use ProofAge\Sdk\Signing\Signer;
use ProofAge\Sdk\Webhooks\WebhookSignatureVerifier;
use ProofAge\Sdk\Webhooks\WebhookVerifier;

const API_KEY = 'pk_test_runtime_smoke';
const SECRET_KEY = 'sk_test_runtime_smoke';
const VERIFICATION_ID = '550e8400-e29b-41d4-a716-446655440000';

$base = $argv[1] ?? throw new InvalidArgumentException('usage: php smoke.php <base-url> [--no-curl] [--tls]');
$noCurl = in_array('--no-curl', $argv, true);
$tls = in_array('--tls', $argv, true);

$report = [
    'ok' => true,
    'sdk' => Client::VERSION,
    'runtime' => sprintf('PHP %s (%s, %d-bit int, %s)', PHP_VERSION, PHP_OS_FAMILY, PHP_INT_SIZE * 8, php_uname('m')),
    'checks' => [],
];

function step(array &$report, string $name, callable $fn): void
{
    try {
        $detail = $fn();
        $report['checks'][] = ['name' => $name, 'ok' => true] + ($detail === null ? [] : ['detail' => $detail]);
    } catch (Throwable $e) {
        $report['ok'] = false;
        $report['checks'][] = ['name' => $name, 'ok' => false, 'error' => get_class($e).': '.$e->getMessage()];
    }
}

function check(bool $condition, string $message): void
{
    if (! $condition) {
        throw new RuntimeException($message);
    }
}

/** @return array<string, mixed> */
function vectors(): array
{
    $path = __DIR__.'/vendor/proofage/php-sdk/resources/hmac-vectors.json';

    return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

function client(string $base, bool $noCurl, array $extra = []): Client
{
    $config = ['api_key' => API_KEY, 'secret_key' => SECRET_KEY, 'base_url' => $base, 'retry_attempts' => 1];
    $config = array_merge($config, $extra);

    if (! $noCurl) {
        return new Client($config);
    }

    $factory = new HttpFactory;

    return new Client($config, new Psr18HttpClient(new GuzzleHttp\Client(['http_errors' => false]), $factory, $factory));
}

if ($noCurl) {
    step($report, 'the default client refuses a runtime without curl_exec with a ProofAgeException that names Psr18HttpClient', function () use ($base) {
        try {
            new Client(['api_key' => API_KEY, 'secret_key' => SECRET_KEY, 'base_url' => $base]);
        } catch (ProofAgeException $e) {
            check(str_contains($e->getMessage(), 'Psr18HttpClient'), 'the message does not name Psr18HttpClient: '.$e->getMessage());

            return $e->getMessage();
        }

        throw new RuntimeException('the client was built although curl_exec is disabled');
    });
}

step($report, 'HMAC vectors (JSON, multipart, timestamped, webhook)', function () {
    $v = vectors();
    $signer = new Signer($v['secret']);
    $count = 0;

    foreach ($v['json'] as $vector) {
        $path = $vector['path'].(isset($vector['query']) ? '?'.Signer::normalizeQueryString($vector['query']) : '');
        check($signer->signRaw($vector['method'], $path, $vector['body']) === $vector['expected'], 'json vector "'.$vector['name'].'"');
        $count++;
    }

    $hashes = static fn (array $files): array => array_map(
        static fn (array $f): string => (new FilePart($f['field'], $f['filename'], (string) base64_decode($f['content_base64'], true)))->sha256(),
        $files,
    );

    foreach ($v['multipart'] as $vector) {
        check($signer->signMultipart($vector['method'], $vector['path'], $vector['fields'], $hashes($vector['files'])) === $vector['expected'], 'multipart vector "'.$vector['name'].'"');
        $count++;
    }

    foreach ($v['timestamped'] as $vector) {
        if ($vector['form'] === 'multipart') {
            $signature = $signer->signMultipart($vector['method'], $vector['path'], $vector['fields'], $hashes($vector['files']), $vector['timestamp']);
        } else {
            $path = $vector['path'].(isset($vector['query']) ? '?'.Signer::normalizeQueryString($vector['query']) : '');
            $signature = $signer->signRaw($vector['method'], $path, $vector['body'], $vector['timestamp']);
        }
        check($signature === $vector['expected'], 'timestamped vector "'.$vector['name'].'"');
        $count++;
    }

    $verifier = new WebhookSignatureVerifier($v['secret']);

    foreach ($v['webhook'] as $vector) {
        check($verifier->generateSignature($vector['payload'], $vector['timestamp']) === $vector['expected'], 'webhook vector "'.$vector['name'].'"');
        check($verifier->verify($vector['payload'], $vector['timestamp'], $vector['expected']), 'webhook verify "'.$vector['name'].'"');
        $count++;
    }

    return "{$count} vectors";
});

step($report, 'WebhookVerifier accepts a signed delivery and refuses a tampered or stale one', function () {
    $body = json_encode(['event' => 'verification.updated', 'data' => ['id' => VERIFICATION_ID, 'status' => 'approved']], JSON_UNESCAPED_SLASHES);
    $timestamp = time();
    $signature = (new WebhookSignatureVerifier(SECRET_KEY))->generateSignature($body, $timestamp);
    $headers = ['X-HMAC-Signature' => $signature, 'X-Timestamp' => (string) $timestamp, 'X-Auth-Client' => API_KEY];
    $verifier = new WebhookVerifier(API_KEY, SECRET_KEY);

    $verifier->verifyHeaders($headers, $body);

    foreach ([
        'tampered' => [$headers, str_replace('approved', 'declined', $body)],
        'stale' => [['X-Timestamp' => (string) ($timestamp - 3600), 'X-HMAC-Signature' => (new WebhookSignatureVerifier(SECRET_KEY))->generateSignature($body, $timestamp - 3600)] + $headers, $body],
    ] as $name => [$h, $b]) {
        try {
            $verifier->verifyHeaders($h, $b);
        } catch (WebhookVerificationException) {
            continue;
        }

        throw new RuntimeException("a {$name} delivery was accepted");
    }
});

$client = null;

step($report, 'build a client', function () use (&$client, $base, $noCurl) {
    $client = client($base, $noCurl);
});

if ($client !== null) {
    step($report, 'create (JSON body, Idempotency-Key, X-Timestamp)', function () use ($client) {
        $created = $client->verifications()->create(['external_id' => 'runtime-smoke', 'external_metadata' => ['name' => 'Jürgen 🙂']]);
        check(str_starts_with((string) ($created['url'] ?? ''), 'https://'), 'no url in the response');

        return $created['id'];
    });

    step($report, 'list (signed, normalized query string)', function () use ($client) {
        $page = $client->verifications()->list(['status' => ['approved', 'declined'], 'external_id' => 'a b,c', 'limit' => 5]);
        check(is_array($page['data'] ?? null), 'no data array');
    });

    step($report, 'get', function () use ($client) {
        check(($client->verifications(VERIFICATION_ID)->get()['status'] ?? null) === 'created', 'unexpected status');
    });

    step($report, 'workspace', function () use ($client) {
        check(($client->workspace()->get()['mode'] ?? null) === 'test', 'unexpected mode');
    });

    $bytes = "fake-jpeg-bytes \xC3\xBF\0 end";

    step($report, 'uploadMedia (multipart, file hash in the signature)', function () use ($client, $bytes) {
        $client->verifications(VERIFICATION_ID)->uploadMedia([
            'type' => 'document', 'side' => 'front', 'document' => 'passport',
            'file' => new FilePart('file', 'front.jpg', $bytes), 'device_info' => '{"platform":"test"}',
        ]);
    });

    step($report, 'downloadMedia (stream) and downloadMediaTo (file)', function () use ($client, $bytes) {
        $stream = $client->verifications(VERIFICATION_ID)->downloadMedia('media-1');
        check((string) $stream === $bytes, 'streamed bytes differ');

        $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'proofage-runtime-smoke-'.bin2hex(random_bytes(4)).'.bin';
        $client->verifications(VERIFICATION_ID)->downloadMediaTo('media-1', $path);
        $written = (string) file_get_contents($path);
        @unlink($path);
        check($written === $bytes, 'the file on disk differs');
    });

    step($report, 'a wrong secret is refused (AuthenticationException)', function () use ($base, $noCurl) {
        try {
            client($base, $noCurl, ['secret_key' => SECRET_KEY.'-wrong'])->workspace()->get();
        } catch (AuthenticationException) {
            return;
        }

        throw new RuntimeException('the stand-in accepted a wrong signature');
    });

    step($report, 'an unreachable host is a TransportException, not a PHP error', function () use ($noCurl) {
        try {
            client('http://127.0.0.1:1', $noCurl, ['retry_attempts' => 2, 'retry_delay' => 1])->workspace()->get();
        } catch (TransportException) {
            return;
        }

        throw new RuntimeException('no exception');
    });

    step($report, 'the response event reports a duration in milliseconds', function () use ($client) {
        $seen = null;
        $client->onResponse(static function ($event) use (&$seen): void {
            $seen = $event->durationMs();
        });
        $client->workspace()->get();
        check(is_float($seen) && $seen >= 0.0, 'durationMs is '.var_export($seen, true));
    });
}

if ($tls) {
    step($report, 'HTTPS to the real API finds a CA bundle (expects its 401 for throwaway keys)', function () {
        try {
            $config = ['api_key' => 'pk_test_runtime_smoke', 'secret_key' => 'sk_test_runtime_smoke', 'retry_attempts' => 1];
            (new Client($config))->workspace()->get();
        } catch (AuthenticationException $e) {
            return 'HTTP 401';
        } catch (ProofAgeException $e) {
            if ($e instanceof TransportException) {
                throw $e;
            }

            return 'HTTP '.$e->getCode();
        }

        throw new RuntimeException('the API accepted throwaway keys');
    });
}

echo json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), "\n";
exit($report['ok'] ? 0 : 1);
