<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Webhooks;

use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;

/**
 * The header-level check sequence for an inbound ProofAge webhook, framework-free:
 * which header is missing, does X-Auth-Client match the API key, is X-Timestamp within
 * tolerance, does X-HMAC-Signature verify over `{timestamp}.{rawBody}`.
 *
 * The codes and messages are those of the proofage/laravel-client middleware and are
 * part of the documented contract. CONFIGURATION_ERROR stays with the middleware: it is
 * about config resolution, which the SDK does not do. parse() verifies and returns the typed WebhookDelivery.
 *
 * A body over $maxBodyBytes is refused first, as PAYLOAD_TOO_LARGE (413), before any hashing.
 */
final class WebhookVerifier
{
    public const DEFAULT_MAX_BODY_BYTES = 1024 * 1024;

    private readonly WebhookSignatureVerifier $signatures;

    public function __construct(
        #[\SensitiveParameter] private readonly string $apiKey,
        #[\SensitiveParameter] string $secretKey,
        int $tolerance = 300,
        private readonly int $maxBodyBytes = self::DEFAULT_MAX_BODY_BYTES,
        ?callable $clock = null,
    ) {
        if ($maxBodyBytes < 1) {
            throw new ProofAgeException('maxBodyBytes must be at least 1');
        }

        if ($apiKey === '') {
            throw new ProofAgeException('API key is required');
        }

        if ($secretKey === '') {
            throw new ProofAgeException('Secret key is required');
        }

        $this->signatures = new WebhookSignatureVerifier($secretKey, $tolerance, $clock);
    }

    /**
     * print_r() and var_dump() show the API key masked; the signature verifier masks the secret.
     *
     * @return array{apiKey: string, signatures: WebhookSignatureVerifier, maxBodyBytes: int}
     */
    public function __debugInfo(): array
    {
        return ['apiKey' => '****'.substr($this->apiKey, -4), 'signatures' => $this->signatures, 'maxBodyBytes' => $this->maxBodyBytes];
    }

    /**
     * @throws WebhookVerificationException with, in this order: PAYLOAD_TOO_LARGE (413), MISSING_SIGNATURE,
     *                                      MISSING_TIMESTAMP, MISSING_AUTH_CLIENT, INVALID_AUTH_CLIENT,
     *                                      TIMESTAMP_TOO_OLD, INVALID_SIGNATURE (all 401)
     */
    public function verify(
        ?string $signature,
        ?string $timestamp,
        #[\SensitiveParameter] ?string $authClient,
        #[\SensitiveParameter] string $rawBody,
    ): void {
        if (strlen($rawBody) > $this->maxBodyBytes) {
            throw new WebhookVerificationException('PAYLOAD_TOO_LARGE', 'The webhook body is too large', 413);
        }

        if (! $signature) {
            throw new WebhookVerificationException('MISSING_SIGNATURE', 'X-HMAC-Signature header is required');
        }

        if (! $timestamp) {
            throw new WebhookVerificationException('MISSING_TIMESTAMP', 'X-Timestamp header is required');
        }

        if (! $authClient) {
            throw new WebhookVerificationException('MISSING_AUTH_CLIENT', 'X-Auth-Client header is required');
        }

        // The API key is a credential: compared in constant time, like the signature below.
        if (! hash_equals($this->apiKey, $authClient)) {
            throw new WebhookVerificationException('INVALID_AUTH_CLIENT', 'X-Auth-Client header is invalid');
        }

        $timestampInt = (int) $timestamp;

        if (! $this->signatures->isTimestampValid($timestampInt)) {
            throw new WebhookVerificationException('TIMESTAMP_TOO_OLD', 'Timestamp is too old');
        }

        if (! $this->signatures->verify($rawBody, $timestampInt, $signature)) {
            throw new WebhookVerificationException('INVALID_SIGNATURE', 'HMAC signature is invalid');
        }
    }

    /**
     * Case-insensitive header lookup, then verify().
     *
     * @param  array<string, string|list<string>>  $headers
     *
     * @throws WebhookVerificationException
     */
    public function verifyHeaders(#[\SensitiveParameter] array $headers, #[\SensitiveParameter] string $rawBody): void
    {
        $this->verify(
            self::header($headers, 'X-HMAC-Signature'),
            self::header($headers, 'X-Timestamp'),
            self::header($headers, 'X-Auth-Client'),
            $rawBody,
        );
    }

    /**
     * verifyHeaders(), then the typed event.
     *
     * @param  array<string, string|list<string>>  $headers
     *
     * @throws WebhookVerificationException a failed check, or INVALID_PAYLOAD (400) for a correctly signed body that is not a webhook
     */
    public function parse(#[\SensitiveParameter] array $headers, #[\SensitiveParameter] string $rawBody): WebhookDelivery
    {
        $this->verifyHeaders($headers, $rawBody);

        return WebhookDelivery::fromVerified($headers, $rawBody);
    }

    /** @param array<string, string|list<string>> $headers */
    private static function header(array $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) !== 0) {
                continue;
            }

            if (is_array($value)) {
                return $value[0] ?? null;
            }

            return $value;
        }

        return null;
    }
}
