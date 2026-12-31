<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Webhooks;

class WebhookSignatureVerifier
{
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

    /** Over the raw body only: a re-serialised copy of the same JSON does not verify. */
    public function verify(#[\SensitiveParameter] string $payload, int $timestamp, string $signature): bool
    {
        return hash_equals($this->generateSignature($payload, $timestamp), $signature);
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
}
