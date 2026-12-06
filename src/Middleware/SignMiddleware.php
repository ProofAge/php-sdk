<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Middleware;

use ProofAge\Sdk\Events\ErrorEvent;
use ProofAge\Sdk\Events\Redactor;
use ProofAge\Sdk\Events\RequestEvent;
use ProofAge\Sdk\Events\ResponseEvent;
use ProofAge\Sdk\Exceptions\TransportException;
use ProofAge\Sdk\Http\Clock;
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Http\Response;
use ProofAge\Sdk\Http\SdkIdentity;
use ProofAge\Sdk\Signing\Signer;

/**
 * The innermost layer: adds X-API-Key, X-Timestamp and X-HMAC-Signature to whatever reaches it, so
 * nothing a user middleware does can invalidate the signature, sets the SDK identification
 * headers (X-ProofAge-Sdk, the default User-Agent) for the same reason, and fires the events
 * around the transport call. The timestamp is read and the signature computed on every attempt,
 * so a retry carries a fresh pair: the API accepts a timestamped request once and refuses a
 * repeated signature with 401 REPLAYED_REQUEST. Duration is measured here with hrtime() and attached to
 * the response before onResponse fires: one clock, one place.
 */
final class SignMiddleware
{
    /** @var array<int|string, callable(RequestEvent): void> */
    private array $onRequest = [];

    /** @var array<int|string, callable(ResponseEvent): void> */
    private array $onResponse = [];

    /** @var array<int|string, callable(ErrorEvent): void> */
    private array $onError = [];

    private readonly Clock $clock;

    /**
     * @param  Clock|callable(): int|null  $clock  Unix time in seconds for X-Timestamp; defaults to time().
     *                                             Client shares one Clock with RetryMiddleware; tests inject a fixed one.
     */
    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        private readonly Signer $signer,
        private readonly ?SdkIdentity $identity = null,
        Clock|callable|null $clock = null,
    ) {
        $this->clock = Clock::from($clock);
    }

    /**
     * What print_r() and var_dump() show: the API key masked, the signer (which masks its
     * own secret), and listener counts rather than the listeners, whose captured state is
     * the consumer's business and can be arbitrarily large.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return [
            'apiKey' => Redactor::apiKey($this->apiKey),
            'signer' => $this->signer,
            'listeners' => [
                'onRequest' => count($this->onRequest),
                'onResponse' => count($this->onResponse),
                'onError' => count($this->onError),
            ],
        ];
    }

    /**
     * @param  callable(RequestEvent): void  $listener
     * @param  string|null  $name  a named listener replaces the one registered under that name,
     *                             so registering it again does not stack copies
     */
    public function onRequest(callable $listener, ?string $name = null): self
    {
        if ($name === null) {
            $this->onRequest[] = $listener;
        } else {
            $this->onRequest["name:{$name}"] = $listener;
        }

        return $this;
    }

    /**
     * @param  callable(ResponseEvent): void  $listener
     * @param  string|null  $name  a named listener replaces the one registered under that name,
     *                             so registering it again does not stack copies
     */
    public function onResponse(callable $listener, ?string $name = null): self
    {
        if ($name === null) {
            $this->onResponse[] = $listener;
        } else {
            $this->onResponse["name:{$name}"] = $listener;
        }

        return $this;
    }

    /**
     * @param  callable(ErrorEvent): void  $listener
     * @param  string|null  $name  a named listener replaces the one registered under that name,
     *                             so registering it again does not stack copies
     */
    public function onError(callable $listener, ?string $name = null): self
    {
        if ($name === null) {
            $this->onError[] = $listener;
        } else {
            $this->onError["name:{$name}"] = $listener;
        }

        return $this;
    }

    /**
     * @param  callable(Request): Response  $next
     */
    public function handle(Request $request, callable $next): Response
    {
        if ($this->identity !== null) {
            $request = $this->identity->apply($request);
        }

        $timestamp = (string) $this->clock->stamp();

        $signed = $request
            ->withHeader('X-API-Key', $this->apiKey)
            ->withHeader('X-Timestamp', $timestamp)
            ->withHeader('X-HMAC-Signature', $this->signer->sign($request, $timestamp));

        $requestEvent = new RequestEvent($signed);

        foreach ($this->onRequest as $listener) {
            $listener($requestEvent);
        }

        $start = hrtime(true);

        try {
            $response = $next($signed);
        } catch (TransportException $error) {
            $errorEvent = new ErrorEvent($error, $requestEvent, self::elapsedMs($start));

            foreach ($this->onError as $listener) {
                $listener($errorEvent);
            }

            throw $error;
        }

        $response = $response->withDurationMs(self::elapsedMs($start));
        $responseEvent = new ResponseEvent($response);

        foreach ($this->onResponse as $listener) {
            $listener($responseEvent);
        }

        return $response;
    }

    /** hrtime(true) is an int on 64-bit PHP and a float on 32-bit PHP, which has no int wide enough for nanoseconds. */
    private static function elapsedMs(int|float $start): float
    {
        return (hrtime(true) - $start) / 1e6;
    }
}
