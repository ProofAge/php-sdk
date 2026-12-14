<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Webhooks;

class WebhookSignatureVerifier
{
    /**
     * A body larger than this is checked against its raw bytes only, never re-encoded: the fallback
     * decodes input that is not authenticated yet.
     */
    public const CANONICAL_FALLBACK_MAX_BYTES = 128 * 1024;

    /** @var \Closure(): int|null */
    private ?\Closure $clock = null;

    /**
     * @param  callable(): int|null  $clock  Unix seconds; defaults to time()
     */
    public function __construct(
        #[\SensitiveParameter] protected string $secretKey,
        protected int $tolerance = 300,
        ?callable $clock = null,
    ) {
        $this->clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    /**
     * print_r() and var_dump() never see the secret. var_export() and reflection bypass this.
     *
     * @return array{secretKey: string, tolerance: int}
     */
    public function __debugInfo(): array
    {
        return ['secretKey' => '[redacted]', 'tolerance' => $this->tolerance];
    }

    public function verify(#[\SensitiveParameter] string $payload, int $timestamp, string $signature): bool
    {
        $expected = $this->generateSignature($payload, $timestamp);

        if (hash_equals($expected, $signature)) {
            return true;
        }

        if (strlen($payload) > self::CANONICAL_FALLBACK_MAX_BYTES) {
            return false;
        }

        $canonicalPayload = $this->canonicalizeJsonPayload($payload);

        return $canonicalPayload !== null
            && $canonicalPayload !== $payload
            && hash_equals($this->generateSignature($canonicalPayload, $timestamp), $signature);
    }

    /**
     * Compared with this host's clock, as the Node SDK does: a delivery is the server's clock
     * against yours, and the skew correction of outbound requests (Clock) does not apply to it.
     * A host more than $tolerance seconds off refuses every webhook with TIMESTAMP_TOO_OLD.
     */
    public function isTimestampValid(int $timestamp): bool
    {
        return abs(($this->clock === null ? time() : ($this->clock)()) - $timestamp) <= $this->tolerance;
    }

    public function generateSignature(#[\SensitiveParameter] string $payload, int $timestamp): string
    {
        return hash_hmac('sha256', $timestamp.'.'.$payload, $this->secretKey);
    }

    protected function canonicalizeJsonPayload(string $payload): ?string
    {
        if ($payload === '') {
            return null;
        }

        $decoded = json_decode($payload, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return null;
        }

        $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? null : $encoded;
    }
}
