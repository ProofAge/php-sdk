<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Http;

use ProofAge\Sdk\Exceptions\TransportException;

/**
 * How many attempts a request gets and what earns another one. A constant delay, no backoff and no
 * jitter, except that a 429 (and a 409 IDEMPOTENCY_KEY_IN_PROGRESS) is waited out for exactly the
 * Retry-After it carries, up to the cap.
 */
final class RetryPolicy
{
    /**
     * Methods a repeated request cannot do harm with. Everything else - POST (create, consent,
     * upload, submit, blocked-face), PATCH and DELETE - is retried only as a POST is.
     */
    private const IDEMPOTENT_METHODS = ['GET', 'HEAD'];

    public const IDEMPOTENCY_KEY_HEADER = 'Idempotency-Key';

    /** The 409 the API answers while the first request with the same Idempotency-Key is still running. */
    private const IN_PROGRESS_CODE = 'IDEMPOTENCY_KEY_IN_PROGRESS';

    /** A 429 that does not clear within seconds (it clears over 24 hours), so it is never retried. */
    public const NOT_RETRIED_429_CODE = 'REAUTH_RATE_LIMITED';

    /** Default longest Retry-After waited out, in seconds. */
    public const DEFAULT_RETRY_AFTER_CAP = 60;

    /** Total attempts, >= 1. */
    public readonly int $maxAttempts;

    /**
     * @param  \Closure(Request, ?Response, ?TransportException): bool  $decide
     * @param  int  $retryAfterCap  seconds: the longest Retry-After the SDK waits out; a longer one is raised at once
     */
    public function __construct(
        int $maxAttempts,
        public readonly int $delayMs,
        private readonly \Closure $decide,
        public readonly int $retryAfterCap = self::DEFAULT_RETRY_AFTER_CAP,
    ) {
        $this->maxAttempts = max(1, $maxAttempts);
    }

    /**
     * The policy of every JSON and multipart call.
     *
     * An idempotent request (GET, HEAD, or a call Client marked as carrying an Idempotency-Key) is
     * retried after a transport failure, a 408, a 429, or a 5xx (any non-2xx that is not a 4xx).
     *
     * Any other request (a POST, a DELETE) is retried only when a retry cannot make the server act
     * twice: after a transport failure the transport marked as never sent (DNS, connection refused,
     * TLS handshake), or after a 429, which the API's rate limiter sends before the request is
     * handled. A 5xx, a timeout or a 408 is not retried: the server may already have created the
     * verification, stored the upload or submitted it, and a second attempt would do it again. The
     * caller decides, knowing what it sent.
     *
     * A 429 is retried on every method: with a readable Retry-After (whole seconds) it waits that
     * long, without one it backs off by $delayMs. A Retry-After above $retryAfterCap is not waited
     * out: the call ends in RateLimitException carrying the wait. A 429 REAUTH_RATE_LIMITED (more
     * than 10 face re-verifications of one reference in 24 hours) is never retried and carries no
     * wait: it does not clear within seconds.
     *
     * $idempotent overrides what the method says. False gives a call the rules of a POST whatever
     * its method: the erasure DELETE (/verifications/{id}/personal-data) must not be repeated after
     * a 409, a 5xx or a timeout, because the erasure may already have happened, and the API answers
     * 409 or 503 with its own Retry-After for the caller to act on. Null (the default) goes by the
     * method.
     *
     * A request Client marked as carrying an Idempotency-Key ({@see Request::$idempotencyKeyed}; a
     * header added by a middleware does not count, the API ignores the key on other endpoints) is
     * idempotent whatever its method: the API replays the first response for the same key and
     * request, so a retry cannot create twice. It then gets the rules of a GET, plus a retry of 409
     * IDEMPOTENCY_KEY_IN_PROGRESS (the first attempt is still running), which waits out the
     * response's Retry-After up to the cap. $idempotent = false still wins over the key.
     */
    public static function interactive(int $attempts = 3, int $delayMs = 1000, ?bool $idempotent = null, int $retryAfterCap = self::DEFAULT_RETRY_AFTER_CAP): self
    {
        $override = $idempotent;

        return new self($attempts, $delayMs, static function (Request $request, ?Response $response, ?TransportException $error) use ($override, $retryAfterCap): bool {
            $idempotent = $override ?? (self::isIdempotent($request->method) || $request->idempotencyKeyed);

            if ($error !== null) {
                return $idempotent || ! $error->requestMayHaveBeenSent();
            }

            if ($response === null || $response->successful()) {
                return false;
            }

            if ($response->status() === 429) {
                return self::errorCode($response) !== self::NOT_RETRIED_429_CODE && self::waitIsWithinCap($response, $retryAfterCap);
            }

            if ($response->status() === 409 && $idempotent && $request->idempotencyKeyed) {
                return self::errorCode($response) === self::IN_PROGRESS_CODE && self::waitIsWithinCap($response, $retryAfterCap);
            }

            if ($response->status() === 408) {
                return $idempotent;
            }

            if ($response->status() >= 400 && $response->status() < 500) {
                return false;
            }

            return $idempotent;
        }, $retryAfterCap);
    }

    /** Whether the response's readable Retry-After, if it has one, is at most the cap. An absent or unreadable one is a backoff, not a wait. */
    private static function waitIsWithinCap(Response $response, int $retryAfterCap): bool
    {
        $seconds = self::retryAfterSeconds($response);

        return $seconds === null || $seconds <= $retryAfterCap;
    }

    /**
     * ProofAgeClient::newDownloadHttpRequest(): never an HTTP status, and a transport failure only when the
     * request never left (DNS, connection refused, TLS handshake).
     *
     * A download runs from a queue whose own backoff owns the wait, so an in-process retry
     * is not free: on 429 it spends the same per-minute budget that just refused us, and any
     * sleep blocks the worker rather than releasing the job. Honouring Retry-After here would
     * block it for longer still. So HTTP statuses are never retried — the caller's queue
     * decides — and only a connection failure before the request left is, if the operator raises
     * download_retry_attempts above the default of 1 (no retries at all). A partly consumed stream cannot
     * be replayed, so a timeout or a failure mid-body is never retried (STANDARD section 6).
     *
     * The interactive path keeps its 3 quick retries: there a user is waiting and there is
     * no queue to hand the wait to.
     */
    public static function download(int $attempts = 1, int $delayMs = 1000): self
    {
        return new self($attempts, $delayMs, static fn (Request $request, ?Response $response, ?TransportException $error): bool => $error !== null && ! $error->requestMayHaveBeenSent());
    }

    /**
     * The API's error code: `error.code`, else the top-level `code` (the flat shape of a 402 or an
     * upload quality error), else null.
     */
    public static function errorCode(Response $response): ?string
    {
        $code = $response->json('error.code') ?? $response->json('code');

        return is_string($code) ? $code : null;
    }

    /**
     * The Retry-After header as whole seconds: 1 to 9 digits, else null (an HTTP date, a fraction, a
     * negative number or a value too large to be a wait all read as absent).
     */
    public static function retryAfterSeconds(?Response $response): ?int
    {
        $header = $response?->header('Retry-After');

        if ($header === null || preg_match('/^\d{1,9}\z/', trim($header)) !== 1) {
            return null;
        }

        return (int) trim($header);
    }

    public static function isIdempotent(string $method): bool
    {
        return in_array(strtoupper($method), self::IDEMPOTENT_METHODS, true);
    }

    /**
     * Milliseconds to wait before the next attempt: for a 429, and for a 409
     * IDEMPOTENCY_KEY_IN_PROGRESS, exactly the response's readable Retry-After ($delayMs is neither
     * added nor a floor); otherwise the constant delay.
     */
    public function waitMs(?Response $response = null): int
    {
        if ($response === null || ! in_array($response->status(), [409, 429], true)) {
            return $this->delayMs;
        }

        if ($response->status() === 409 && self::errorCode($response) !== self::IN_PROGRESS_CODE) {
            return $this->delayMs;
        }

        $seconds = self::retryAfterSeconds($response);

        return $seconds === null ? $this->delayMs : $seconds * 1000;
    }

    public function shouldRetry(Request $request, ?Response $response, ?TransportException $error): bool
    {
        return ($this->decide)($request, $response, $error);
    }
}
