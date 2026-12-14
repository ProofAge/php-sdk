<?php

declare(strict_types=1);

namespace ProofAge\Sdk;

use ProofAge\Sdk\Exceptions\DefaultExceptionFactory;
use ProofAge\Sdk\Exceptions\ExceptionFactory;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Http\Body\FilePart;
use ProofAge\Sdk\Http\Body\MultipartBody;
use ProofAge\Sdk\Http\Body\RawBody;
use ProofAge\Sdk\Http\Clock;
use ProofAge\Sdk\Http\Curl\CurlHttpClient;
use ProofAge\Sdk\Http\HttpClient;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Http\Response;
use ProofAge\Sdk\Http\RetryPolicy;
use ProofAge\Sdk\Http\SdkIdentity;
use ProofAge\Sdk\Middleware\Pipeline;
use ProofAge\Sdk\Middleware\RetryMiddleware;
use ProofAge\Sdk\Middleware\SignMiddleware;
use ProofAge\Sdk\Resources\VerificationResource;
use ProofAge\Sdk\Resources\WebhookSubscriptionResource;
use ProofAge\Sdk\Resources\WorkspaceResource;
use ProofAge\Sdk\Signing\Signer;
use ProofAge\Sdk\Stream\ResourceStream;

/**
 * Entry point. Validates config, builds requests, runs them through
 * Retry -> user middleware -> Sign -> transport, and maps a non-2xx response to an
 * exception through the ExceptionFactory seam.
 *
 * Not final: consumers mock it, and the Laravel package subclasses it.
 */
class Client
{
    /**
     * This package's version, reported in X-ProofAge-Sdk and User-Agent. Equal to the newest
     * released heading in CHANGELOG.md (tests/VersionTest.php); bumped in the release commit.
     */
    public const VERSION = '0.18.0';

    /** The ProofAge SDK standard this package implements (README.md, AGENTS.md and the vendored manifest say the same). */
    public const STANDARD_VERSION = '1';

    /** The API origin used when the config has no `base_url`. */
    public const DEFAULT_BASE_URL = 'https://api.proofage.net';

    /**
     * Sent on every request: `name/version` tokens separated by single spaces, outermost
     * wrapper first and this SDK's `php/{VERSION}` last. Not part of the HMAC signature.
     */
    public const SDK_HEADER = SdkIdentity::HEADER;

    /** One `name/version` token of X-ProofAge-Sdk: a lowercase name and a version without spaces or slashes. */
    private const SDK_TOKEN_PATTERN = '/^[a-z0-9][a-z0-9._-]*\/[0-9A-Za-z][0-9A-Za-z.+_-]*$/';

    /** One or more User-Agent products (`Name/version`), separated by single spaces. */
    private const USER_AGENT_PREFIX_PATTERN = '#^[!\#$%&\'*+.^_`|~0-9A-Za-z-]+(/[!\#$%&\'*+.^_`|~0-9A-Za-z-]+)?( [!\#$%&\'*+.^_`|~0-9A-Za-z-]+(/[!\#$%&\'*+.^_`|~0-9A-Za-z-]+)?)*$#';

    /**
     * The Accept header of a media download.
     *
     * The download endpoint answers 2xx with the file's bytes whatever Accept says, but the
     * server renders its errors - a 404 for a malformed id, a 403 for a verification of
     * another workspace - as JSON only when the request's first acceptable type is JSON.
     * A wildcard-only Accept got an HTML error page there, so the exception carried no code
     * or message. MEDIA_NOT_FOUND, 401 and 429 are JSON either way.
     */
    public const DOWNLOAD_ACCEPT = 'application/json, */*;q=0.8';

    /** @var array<string, mixed> */
    protected array $config;

    private HttpClient $transport;

    private SignMiddleware $sign;

    private Pipeline $pipeline;

    private ExceptionFactory $exceptions;

    /**
     * `sdk_tokens` and `user_agent_prefix` are for a package that wraps this SDK: its
     * `name/version` tokens are prepended to X-ProofAge-Sdk (outermost first) and its products
     * to the default User-Agent. Nothing can remove this SDK's own token.
     *
     * @param  array{api_key?: string, secret_key?: string, base_url?: string, version?: string, timeout?: int, retry_attempts?: int, retry_delay?: int, retry_after_cap?: int, download_retry_attempts?: int, sdk_tokens?: list<string>, user_agent_prefix?: string, ca_bundle?: string}  $config  `ca_bundle` is a CA file or directory for the bundled cURL transport; leave it out to use PHP's and the system's own
     * @param  HttpClient|null  $transport  defaults to CurlHttpClient
     * @param  ExceptionFactory|null  $exceptions  defaults to the SDK's own exception classes
     * @param  callable(int): void|null  $sleep  waits between retry attempts; receives microseconds and
     *                                           defaults to usleep(). A host framework passes its own
     *                                           (Laravel: `Sleep::usleep(...)`) so its test fakes cover
     *                                           the wait instead of the suite sleeping for real.
     * @param  callable(): int|null  $clock  Unix seconds for X-Timestamp and the same-second wait; defaults to time().
     *                                       Tests pass a fake clock together with a fake `$sleep`.
     */
    public function __construct(#[\SensitiveParameter] array $config, ?HttpClient $transport = null, ?ExceptionFactory $exceptions = null, ?callable $sleep = null, ?callable $clock = null)
    {
        $this->config = array_merge([
            'base_url' => self::DEFAULT_BASE_URL,
            'version' => 'v1',
            'timeout' => 30,
            'retry_attempts' => 3,
            'retry_delay' => 1000,
            'retry_after_cap' => 60,
            'download_retry_attempts' => 1,
        ], $config);

        // Assigned before validateConfig() so configuration failures go through the seam too.
        $this->exceptions = $exceptions ?? new DefaultExceptionFactory;

        $this->validateConfig();

        $this->transport = $transport ?? $this->defaultTransport();
        $clock = new Clock($clock);
        $this->sign = new SignMiddleware((string) $this->config['api_key'], new Signer((string) $this->config['secret_key']), $this->sdkIdentity(), $clock);
        $this->pipeline = new Pipeline($this->transport, $this->sign, new RetryMiddleware($sleep, $clock));
    }

    /**
     * The bundled cURL transport, or a configuration error when this PHP cannot run it: ext-curl
     * missing or curl_exec() in disable_functions (shared hosting, hardened containers). Without
     * the check the first request would die in a bare `Error` after the client was built.
     */
    private function defaultTransport(): HttpClient
    {
        if (array_filter(['curl_init', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_errno', 'curl_error'], static fn (string $f): bool => ! function_exists($f)) !== []) {
            throw $this->exceptions->configuration(
                'The bundled cURL transport needs ext-curl with curl_exec() and the other curl_* functions enabled (check disable_functions). '
                .'Pass a transport to the client instead, for example new \\ProofAge\\Sdk\\Http\\Psr18\\Psr18HttpClient($psr18Client, $requestFactory, $streamFactory).'
            );
        }

        $caBundle = $this->config['ca_bundle'] ?? null;

        return new CurlHttpClient(is_string($caBundle) && $caBundle !== '' ? $caBundle : null);
    }

    public function workspace(): WorkspaceResource
    {
        return new WorkspaceResource($this);
    }

    public function verifications(?string $id = null): VerificationResource
    {
        return new VerificationResource($this, $id);
    }

    public function webhookSubscriptions(): WebhookSubscriptionResource
    {
        return new WebhookSubscriptionResource($this);
    }

    /**
     * JSON or multipart request with the interactive retry policy.
     *
     * @param  array<string, mixed>  $data  JSON body, or form fields when $files is given
     * @param  array<string, string|\SplFileInfo|FilePart>  $files  form field => path, file object or part
     *
     * @throws ProofAgeException on a non-2xx response (AuthenticationException for 401, ValidationException for 422)
     * @throws Exceptions\TransportException when every attempt failed below HTTP
     * @throws \InvalidArgumentException for a file that does not exist
     */
    public function makeRequest(string $method, string $endpoint, array $data = [], array $files = []): Response
    {
        return $this->sendJsonOrMultipart($method, $endpoint, $data, $files, RetryPolicy::interactive($this->retryAttempts(), $this->retryDelay(), retryAfterCap: $this->retryAfterCap()));
    }

    /**
     * makeRequest() for a create the API de-duplicates (POST /verifications, POST
     * /webhook-subscriptions): it sends an Idempotency-Key, so a retry after a timeout or a
     * 5xx cannot create twice.
     *
     * The key is the caller's, or a fresh UUID v4 when null, and is set once here, before the
     * retry loop: every attempt carries the same key with a fresh X-Timestamp and signature.
     *
     * @internal Called by the resources; not part of the preserved surface.
     *
     * @param  array<string, mixed>  $data  JSON body
     *
     * @throws \InvalidArgumentException for a key that is not 1 to 255 printable ASCII characters
     * @throws ProofAgeException on a non-2xx response
     * @throws Exceptions\TransportException when every attempt failed below HTTP
     */
    public function makeIdempotentRequest(string $method, string $endpoint, array $data = [], ?string $idempotencyKey = null): Response
    {
        $key = $idempotencyKey ?? self::uuidV4();

        if (preg_match('/^[\x21-\x7E]{1,255}$/', $key) !== 1) {
            throw new \InvalidArgumentException('The idempotency key must be 1 to 255 printable ASCII characters (no spaces).');
        }

        return $this->sendJsonOrMultipart($method, $endpoint, $data, [], RetryPolicy::interactive($this->retryAttempts(), $this->retryDelay(), retryAfterCap: $this->retryAfterCap()), [RetryPolicy::IDEMPOTENCY_KEY_HEADER => $key]);
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    /**
     * makeRequest() for a call that must not be repeated blindly whatever its method: it is
     * retried only as a POST is: after a 429 (waiting out its Retry-After up to
     * `retry_after_cap`) or a connection failure that never reached the server, and never after
     * another status, a 409 or a timeout.
     *
     * VerificationResource::erasePersonalData() sends its DELETE through it: a 5xx or a
     * timeout there leaves the outcome unknown, and the API's 409 and 503 carry their own
     * Retry-After for the caller to act on.
     *
     * @internal Called by the resources; not part of the preserved surface.
     *
     * @param  array<string, mixed>  $data  JSON body
     *
     * @throws ProofAgeException on a non-2xx response (AuthenticationException for 401, ValidationException for 422)
     * @throws Exceptions\TransportException when every attempt failed below HTTP
     */
    public function makeNonIdempotentRequest(string $method, string $endpoint, array $data = []): Response
    {
        return $this->sendJsonOrMultipart($method, $endpoint, $data, [], RetryPolicy::interactive($this->retryAttempts(), $this->retryDelay(), idempotent: false, retryAfterCap: $this->retryAfterCap()));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string|\SplFileInfo|FilePart>  $files
     * @param  array<string, string>  $extraHeaders
     */
    private function sendJsonOrMultipart(string $method, string $endpoint, array $data, array $files, RetryPolicy $retryPolicy, array $extraHeaders = []): Response
    {
        [$url, $path] = $this->resolve($endpoint);
        $headers = ['Accept' => 'application/json'] + $extraHeaders;

        if ($files !== []) {
            $parts = [];

            foreach ($files as $name => $file) {
                $parts[] = $this->filePart((string) $name, $file);
            }

            $body = new MultipartBody($data, $parts);
        } elseif ($data !== []) {
            $body = new RawBody($this->encodeJson($data), 'application/json');
            $headers['Content-Type'] = 'application/json';
        } else {
            $body = null;
        }

        $request = new Request(
            $method,
            $url,
            $path,
            $headers,
            $body,
            $retryPolicy,
            $this->timeout(),
            idempotencyKeyed: $extraHeaders !== [],
        );

        return $this->handleResponse($this->pipeline->send($request));
    }

    /**
     * Fetch a binary endpoint without JSON decoding, with the download retry policy.
     *
     * The public API signs GET requests over method + path with an empty body, which is
     * exactly what a bodyless GET sends, so signing is unchanged. What differs from
     * makeRequest() is that the response body is never decoded and, unless a $sink is
     * given, never held as a string.
     *
     * With a sink, the transport writes to a temporary file next to it (`{sink}.{random}.part`,
     * which is what middleware and events see as Request::$sink) that is renamed over
     * $sink only once the response is 2xx, and removed on a transport failure or an
     * error status. A caller who does not check therefore never finds a JSON error body
     * or an empty file under the media's name, and a previous download at $sink survives
     * a failed one. The exception for an error status still carries the body, read into
     * memory before the file is removed.
     *
     * @param  string|null  $sink  Absolute path to stream the body into. When null the body
     *                             is returned as a PSR-7 stream over php://temp.
     */
    public function makeStreamedRequest(string $method, string $endpoint, ?string $sink = null): Response
    {
        [$url, $path] = $this->resolve($endpoint);
        $request = fn (?string $partial): Request => new Request(
            $method,
            $url,
            $path,
            ['Accept' => self::DOWNLOAD_ACCEPT],
            null,
            RetryPolicy::download($this->downloadRetryAttempts(), $this->retryDelay()),
            $this->timeout(),
            $partial,
            $partial === null,
        );

        if ($sink === null) {
            return $this->handleResponse($this->pipeline->send($request(null)));
        }

        $partial = $sink.'.'.bin2hex(random_bytes(6)).'.part';

        try {
            $response = $this->pipeline->send($request($partial));
        } catch (\Throwable $e) {
            @unlink($partial);

            throw $e;
        }

        return $this->handleResponse($this->commitDownload($response, $partial, $sink));
    }

    /**
     * Move a completed download into place, or take its error body off the disk.
     */
    private function commitDownload(Response $response, string $partial, string $sink): Response
    {
        if (! $response->successful()) {
            $body = $response->body();
            $response->getBody()->close();
            @unlink($partial);

            return new Response($response->status, $response->headers, ResourceStream::fromString($body), $response->request, $response->durationMs);
        }

        $response->getBody()->close();

        if (! @rename($partial, $sink)) {
            @unlink($partial);

            throw new \RuntimeException("Could not move the downloaded file into place at {$sink}");
        }

        return new Response($response->status, $response->headers, ResourceStream::open($sink, 'rb'), $response->request, $response->durationMs);
    }

    /**
     * Runs once per HTTP attempt, before signing; first pushed is outermost.
     *
     * Register middleware and listeners once, where the client is built (a service provider's
     * boot, a container singleton), not per request or per job: a long-lived worker (queue
     * worker, Octane, Swoole) keeps the client, and every registration stays on it. A `$name`
     * makes registering again replace the earlier entry instead of adding another.
     *
     * @param  callable(Request, callable(Request): Response): Response  $middleware
     */
    public function pushMiddleware(callable $middleware, ?string $name = null): static
    {
        $this->pipeline->push($middleware, $name);

        return $this;
    }

    public function removeMiddleware(string $name): static
    {
        $this->pipeline->remove($name);

        return $this;
    }

    /**
     * @param  callable(Events\RequestEvent): void  $listener
     * @param  string|null  $name  a named listener replaces the one registered under that name
     */
    public function onRequest(callable $listener, ?string $name = null): static
    {
        $this->sign->onRequest($listener, $name);

        return $this;
    }

    /**
     * @param  callable(Events\ResponseEvent): void  $listener
     * @param  string|null  $name  a named listener replaces the one registered under that name
     */
    public function onResponse(callable $listener, ?string $name = null): static
    {
        $this->sign->onResponse($listener, $name);

        return $this;
    }

    /**
     * @param  callable(Events\ErrorEvent): void  $listener
     * @param  string|null  $name  a named listener replaces the one registered under that name
     */
    public function onError(callable $listener, ?string $name = null): static
    {
        $this->sign->onError($listener, $name);

        return $this;
    }

    public function transport(): HttpClient
    {
        return $this->transport;
    }

    /**
     * What print_r() and var_dump() show. `error_log(print_r($client, true))` is routine
     * in a catch block, so the secret never appears and the API key is masked the way the
     * events mask it. var_export(), reflection and Symfony's VarDumper bypass this.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $config = $this->config;

        if (isset($config['api_key'])) {
            $config['api_key'] = Events\Redactor::apiKey((string) $config['api_key']);
        }

        if (array_key_exists('secret_key', $config)) {
            $config['secret_key'] = Events\Redactor::REDACTED;
        }

        return [
            'config' => $config,
            'transport' => $this->transport,
            'pipeline' => $this->pipeline,
            'exceptions' => $this->exceptions,
        ];
    }

    /**
     * The base URL without trailing slashes or a trailing `/{version}`. The client appends the
     * version itself, so `https://api.proofage.net/v1`, the address the API reference and the
     * OpenAPI `servers` entry print, would otherwise call `/v1/v1/...` and get a 404. A path
     * prefix in front of the version (a proxy) is kept.
     */
    private static function withoutVersionSuffix(string $baseUrl, string $version): string
    {
        $baseUrl = rtrim($baseUrl, '/');
        $suffix = '/'.trim($version, '/');

        if ($suffix !== '/' && str_ends_with($baseUrl, $suffix)) {
            $baseUrl = rtrim(substr($baseUrl, 0, -strlen($suffix)), '/');
        }

        return $baseUrl;
    }

    protected function validateConfig(): void
    {
        if (empty($this->config['api_key'])) {
            throw $this->exceptions->configuration('API key is required');
        }

        if (empty($this->config['secret_key'])) {
            throw $this->exceptions->configuration('Secret key is required');
        }

        // Absent or null means the default; an explicit empty string is a mistake worth reporting.
        $this->config['base_url'] ??= self::DEFAULT_BASE_URL;

        if (empty($this->config['base_url'])) {
            throw $this->exceptions->configuration('Base URL is required');
        }

        foreach (['timeout' => 1, 'retry_attempts' => 0, 'retry_delay' => 0, 'retry_after_cap' => 0, 'download_retry_attempts' => 0] as $key => $minimum) {
            $this->config[$key] = $this->integerSetting($key, $minimum);
        }

        $caBundle = $this->config['ca_bundle'] ?? null;

        if ($caBundle !== null && (! is_string($caBundle) || ! (is_file($caBundle) || is_dir($caBundle)))) {
            throw $this->exceptions->configuration('ca_bundle must be the path of an existing CA bundle file or directory');
        }

        $this->config['sdk_tokens'] = $this->sdkTokensSetting();
        $this->config['user_agent_prefix'] = $this->userAgentPrefixSetting();
    }

    /**
     * X-ProofAge-Sdk: the wrapper tokens from `sdk_tokens`, then `php/{VERSION}`. The User-Agent
     * is `ProofAge-PHP/{VERSION} (PHP {PHP_VERSION})` behind `user_agent_prefix`.
     */
    private function sdkIdentity(): SdkIdentity
    {
        // A subclass that overrides validateConfig() never stores these: default them.
        /** @var list<string> $tokens */
        $tokens = $this->config['sdk_tokens'] ?? [];
        $prefix = (string) ($this->config['user_agent_prefix'] ?? '');

        return new SdkIdentity(
            [...$tokens, 'php/'.self::VERSION],
            ($prefix === '' ? '' : $prefix.' ').'ProofAge-PHP/'.self::VERSION.' (PHP '.PHP_VERSION.')',
        );
    }

    /** @return list<string> */
    private function sdkTokensSetting(): array
    {
        $tokens = $this->config['sdk_tokens'] ?? [];

        if (! is_array($tokens) || ! array_is_list($tokens)) {
            throw $this->exceptions->configuration('sdk_tokens must be a list of "name/version" strings, '.get_debug_type($tokens).' given');
        }

        foreach ($tokens as $token) {
            if (! is_string($token) || preg_match(self::SDK_TOKEN_PATTERN, $token) !== 1) {
                $shown = is_string($token) ? json_encode($token, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : get_debug_type($token);

                throw $this->exceptions->configuration("sdk_tokens entries must be \"name/version\" with a lowercase name and no spaces, {$shown} given");
            }
        }

        return $tokens;
    }

    private function userAgentPrefixSetting(): string
    {
        $prefix = $this->config['user_agent_prefix'] ?? '';

        if (! is_string($prefix) || ($prefix !== '' && preg_match(self::USER_AGENT_PREFIX_PATTERN, $prefix) !== 1)) {
            $shown = is_string($prefix) ? json_encode($prefix, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : get_debug_type($prefix);

            throw $this->exceptions->configuration("user_agent_prefix must be User-Agent products (\"Name/version\") separated by single spaces, {$shown} given");
        }

        return $prefix;
    }

    /**
     * An integer, or an integer-valued string as getenv() hands them over, at or above
     * $minimum. A float is rejected rather than truncated: `timeout => 0.5` used to become
     * (int) 0, which cURL reads as "no timeout", so a caller asking for half a second
     * waited forever. Zero attempts stay accepted and clamp to one, as they always have.
     */
    private function integerSetting(string $key, int $minimum): int
    {
        $value = $this->config[$key] ?? null;

        if (is_string($value) && preg_match('/^\d+$/', $value) === 1) {
            $value = (int) $value;
        }

        if (! is_int($value) || $value < $minimum) {
            $shown = is_scalar($value) || $value === null ? var_export($value, true) : get_debug_type($value);
            $expected = $minimum > 0 ? 'a positive integer' : 'a non-negative integer';

            throw $this->exceptions->configuration("{$key} must be {$expected}, {$shown} given");
        }

        return $value;
    }

    protected function handleResponse(Response $response): Response
    {
        if ($response->successful()) {
            return $response;
        }

        throw $this->exceptions->fromResponse($response);
    }

    /**
     * The URL to send and the canonical path to sign: `/{version}/{endpoint}`, with any
     * query string normalized the way the server normalizes it before signing.
     *
     * The signed path has to be the path the transport puts on the wire, and the server
     * signs that raw request-target (Symfony's getPathInfo() does not decode it). So each
     * segment is percent-encoded here, once, and anything a transport would rewrite before
     * sending - `.` and `..` segments, a `#fragment`, whitespace, control characters - is
     * rejected instead of being signed one way and sent another, which surfaced as a 401
     * "HMAC signature is invalid" where a 404 was due.
     *
     * @return array{string, string} [url, path]
     *
     * @throws \InvalidArgumentException for an endpoint no transport could send as given
     */
    private function resolve(string $endpoint): array
    {
        if (str_contains($endpoint, '#')) {
            throw new \InvalidArgumentException("Invalid endpoint \"{$endpoint}\": a fragment (#) is never sent to the server");
        }

        $endpoint = ltrim($endpoint, '/');
        $query = '';

        if (($mark = strpos($endpoint, '?')) !== false) {
            $query = substr($endpoint, $mark + 1);
            $endpoint = substr($endpoint, 0, $mark);
        }

        $endpoint = implode('/', array_map(
            static function (string $segment) use ($endpoint): string {
                if ($segment === '.' || $segment === '..') {
                    throw new \InvalidArgumentException("Invalid endpoint \"{$endpoint}\": \".\" and \"..\" segments are resolved by the transport before sending");
                }

                if (preg_match('/[\s\x00-\x1F\x7F]/', $segment) === 1) {
                    throw new \InvalidArgumentException('Invalid endpoint '.json_encode($endpoint, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE).': whitespace and control characters are not allowed in a path segment');
                }

                return rawurlencode($segment);
            },
            explode('/', $endpoint),
        ));

        $version = (string) $this->config['version'];
        $baseUrl = self::withoutVersionSuffix((string) $this->config['base_url'], $version);

        $path = '/'.$version.'/'.$endpoint;
        $url = "{$baseUrl}/{$version}/{$endpoint}";

        $normalized = Signer::normalizeQueryString($query);

        if ($normalized !== '') {
            $path .= '?'.$normalized;
            $url .= '?'.$normalized;
        }

        return [$url, $path];
    }

    /** @param array<string, mixed> $data */
    private function encodeJson(array $data): string
    {
        try {
            return json_encode($data, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw $this->exceptions->configuration('Request body is not JSON-encodable', $e);
        }
    }

    private function filePart(string $name, mixed $file): FilePart
    {
        if (is_string($file) || $file instanceof \SplFileInfo || $file instanceof FilePart) {
            return FilePart::from($name, $file);
        }

        throw new \InvalidArgumentException("Unsupported file for field {$name}: expected a path, an SplFileInfo or a FilePart");
    }

    private function timeout(): int
    {
        return (int) $this->config['timeout'];
    }

    private function retryAttempts(): int
    {
        return max(1, (int) $this->config['retry_attempts']);
    }

    private function retryDelay(): int
    {
        return (int) $this->config['retry_delay'];
    }

    private function retryAfterCap(): int
    {
        return max(0, (int) ($this->config['retry_after_cap'] ?? 60));
    }

    private function downloadRetryAttempts(): int
    {
        return max(1, (int) ($this->config['download_retry_attempts'] ?? 1));
    }
}
