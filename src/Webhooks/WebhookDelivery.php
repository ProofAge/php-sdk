<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Webhooks;

use ProofAge\Sdk\Enums\VerificationReason;
use ProofAge\Sdk\Enums\VerificationStatus;
use ProofAge\Sdk\Enums\WebhookEvent;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;

/**
 * A verified inbound webhook, read.
 *
 * Dispatch on $event first: `data.updated` is a document correction, not a decision
 * ({@see isDecision()}). A payload without `event` (a retry of an older delivery) is read as
 * `status.updated`. $status, $reason and $event are the plain strings the API sent; the
 * *Case() accessors give the typed value, or null for one this SDK version does not know
 * (to be handled, not asserted). $deliveryId is the same across ProofAge's automatic retries
 * and is not covered by the signature: de-duplicate on it, never rely on it as a defence.
 */
final class WebhookDelivery
{
    public const DELIVERY_ID_HEADER = 'X-ProofAge-Webhook-Delivery-Id';

    /**
     * @param  array<string, mixed>  $payload  the decoded body
     */
    private function __construct(
        public readonly string $verificationId,
        public readonly string $event,
        public readonly string $status,
        public readonly ?string $reason,
        public readonly ?string $deliveryId,
        public readonly array $payload,
    ) {}

    /**
     * For a caller that verified the request itself.
     *
     * @param  array<string, string|list<string>>  $headers
     *
     * @throws WebhookVerificationException INVALID_PAYLOAD (400) unless the body is a JSON object with a string
     *                                      `verification_id` and `status`, an `event` that is a string or absent,
     *                                      and a `reason` that is a string, null or absent
     */
    public static function fromVerified(#[\SensitiveParameter] array $headers, #[\SensitiveParameter] string $rawBody): self
    {
        $payload = json_decode($rawBody, true);

        if (! is_array($payload) || ($payload !== [] && array_is_list($payload))) {
            throw self::invalid();
        }

        $verificationId = $payload['verification_id'] ?? null;
        $status = $payload['status'] ?? null;
        $event = $payload['event'] ?? WebhookEvent::STATUS_UPDATED->value;
        $reason = $payload['reason'] ?? null;

        if (! is_string($verificationId) || ! is_string($status) || ! is_string($event) || ($reason !== null && ! is_string($reason))) {
            throw self::invalid();
        }

        return new self($verificationId, $event, $status, $reason, self::deliveryId($headers), $payload);
    }

    public function eventCase(): ?WebhookEvent
    {
        return WebhookEvent::tryFrom($this->event);
    }

    public function statusCase(): ?VerificationStatus
    {
        return VerificationStatus::tryFrom($this->status);
    }

    public function reasonCase(): ?VerificationReason
    {
        return $this->reason === null ? null : VerificationReason::tryFrom($this->reason);
    }

    /** True for `status.updated`, the event that reports a decision or a status change. */
    public function isDecision(): bool
    {
        return $this->event === WebhookEvent::STATUS_UPDATED->value;
    }

    private static function invalid(): WebhookVerificationException
    {
        return new WebhookVerificationException('INVALID_PAYLOAD', 'The webhook body is not a ProofAge webhook', 400);
    }

    /** @param array<string, string|list<string>> $headers */
    private static function deliveryId(array $headers): ?string
    {
        foreach ($headers as $name => $value) {
            if (strcasecmp((string) $name, self::DELIVERY_ID_HEADER) !== 0) {
                continue;
            }

            $first = is_array($value) ? ($value[0] ?? null) : $value;

            return is_string($first) && $first !== '' ? $first : null;
        }

        return null;
    }
}
