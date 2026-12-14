<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Testing;

/**
 * A signed webhook request built the way ProofAge sends one, so a handler can be tested without
 * ProofAge: pass $body and $headers to your endpoint (or to WebhookVerifier::parse()).
 *
 * The body is the payload as ProofAge encodes it (slashes and non-ASCII unescaped) and the
 * signature is over those exact bytes. A payload that must be a JSON object needs a non-empty array.
 */
final class SignedWebhook
{
    /**
     * @param  array<string, string>  $headers  X-HMAC-Signature, X-Timestamp, X-Auth-Client, X-ProofAge-Webhook-Delivery-Id
     */
    private function __construct(
        public readonly string $body,
        public readonly array $headers,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @param  int|null  $timestamp  Unix seconds; now by default
     * @param  string|null  $deliveryId  a fresh UUID v4 by default
     */
    public static function make(array $payload, #[\SensitiveParameter] string $apiKey, #[\SensitiveParameter] string $secretKey, ?int $timestamp = null, ?string $deliveryId = null): self
    {
        $timestamp ??= time();
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return new self($body, [
            'X-HMAC-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $secretKey),
            'X-Timestamp' => (string) $timestamp,
            'X-Auth-Client' => $apiKey,
            'X-ProofAge-Webhook-Delivery-Id' => $deliveryId ?? self::uuidV4(),
        ]);
    }

    private static function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
