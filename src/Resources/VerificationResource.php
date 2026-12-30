<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Resources;

use ProofAge\Sdk\Client;
use ProofAge\Sdk\Enums\BlockFaceReasonCode;
use ProofAge\Sdk\Enums\ErasureReasonCode;
use ProofAge\Sdk\Enums\VerificationStatus;
use ProofAge\Sdk\Exceptions\ProofAgeException;
use ProofAge\Sdk\Http\Body\FilePart;
use ProofAge\Sdk\Http\PathSegment;
use ProofAge\Sdk\Http\Response;
use Psr\Http\Message\StreamInterface;

/**
 * The comparison of the expected details with the document. `result` values are `match`, `partial`,
 * `mismatch` and `not_compared` (read them as open strings), and null until a document is compared.
 *
 * @phpstan-type ExpectedDetailsField array{result: string|null, expected: string|null, document: string|null}
 * @phpstan-type ExpectedDetails array{
 *     result: string|null,
 *     fields: array{
 *         first_name?: ExpectedDetailsField,
 *         last_name?: ExpectedDetailsField,
 *         full_name?: ExpectedDetailsField,
 *         date_of_birth?: ExpectedDetailsField
 *     }
 * }
 */
class VerificationResource
{
    public const GENDER_FEMALE = 0;

    public const GENDER_MALE = 1;

    protected Client $client;

    protected ?string $verificationId;

    public function __construct(Client $client, ?string $verificationId = null)
    {
        $this->client = $client;
        $this->verificationId = $verificationId;
    }

    /**
     * The bound verification id as one path segment.
     *
     * @throws \InvalidArgumentException for an id that cannot be one segment ({@see PathSegment::of()})
     */
    private function verificationSegment(): string
    {
        return PathSegment::of((string) $this->verificationId, 'verification id');
    }

    /**
     * Create a new verification.
     *
     * `callback_url` is where the person's browser is sent when they finish, overriding the
     * workspace's redirect URL for this verification (it comes back as `redirect_url`). It
     * is not a webhook: status webhooks always go to the workspace's webhook URL.
     * `fingerprint` and `page_url` are deprecated: the ProofAge widget sends them, they are not
     * part of the public API, and they will be removed from this shape in a future minor release.
     *
     * `reference_verification_id` makes the session a face re-verification: the id of an approved,
     * document-based verification of the same workspace. The person takes a selfie only, it is
     * compared with the face of that verification and decided on the spot; not billed, taken in
     * the hosted page `url` opens, and the request must be signed (the client signs every
     * request). The response, find(), list() and the webhooks then carry a `reauth` array; any
     * other verification has no `reauth` key. A refusal throws: 404 REFERENCE_VERIFICATION_NOT_FOUND,
     * 422 REFERENCE_NOT_APPROVED, REFERENCE_NOT_SUPPORTED or REFERENCE_UNAVAILABLE (a
     * ValidationException), 429 REAUTH_RATE_LIMITED.
     *
     * `expected_details` is the name and date of birth you expect, compared with the ID
     * document: `first_name` with `last_name`, or `full_name`, and `date_of_birth` (`YYYY-MM-DD`)
     * alone or with either. Identity (KYC) workspaces only, signed requests only. An unsigned
     * request throws 401 MISSING_SIGNATURE, a refused value a ValidationException with the field
     * under `expected_details`. find(), get(), setTestOutcome() and the webhooks then carry an
     * `expected_details` array; the create response and list() do not.
     *
     * Every call sends an `Idempotency-Key`: a fresh UUID v4, or `$idempotencyKey` (1 to 255
     * printable ASCII characters). The SDK reuses it on its own retries, so a timeout or a 5xx
     * never creates a second verification; pass your own key, stored with your order, to make a
     * retry of your own call safe too. The API replays the first response for 24 hours; the
     * same key with a different request throws 409 `IDEMPOTENCY_KEY_REUSED`.
     *
     * `status` is one of the {@see VerificationStatus} values; read it with tryFrom().
     * `duplicate_check` lists the accounts whose face matched this one (`duplicate_count`
     * spans every match, the list may be shorter). `erasure` is null until the personal data
     * is erased, then says when and why.
     *
     * @param  array{
     *     fingerprint?: string,
     *     callback_url?: string,
     *     external_id?: string,
     *     external_metadata?: array<string, mixed>,
     *     metadata?: array<string, mixed>,
     *     reference_verification_id?: string,
     *     expected_details?: array{first_name?: string, last_name?: string, full_name?: string, date_of_birth?: string},
     *     page_url?: string
     * }  $data
     * @return array{
     *     id: string,
     *     external_id: string|null,
     *     external_metadata: array<string, mixed>|null,
     *     redirect_url: string|null,
     *     status: string,
     *     reason: string|null,
     *     duplicate_check: array{
     *         checked: bool,
     *         duplicate_count: int,
     *         duplicates: list<array{verification_id: string|null, external_id: string|null, similarity_score: float|null, verified_at: string|null}>
     *     },
     *     erasure: array{erased_at: string, scope: string, reason: string|null, requested_via: string|null}|null,
     *     privacy_mode: string,
     *     private_discard_media: bool|null,
     *     private_skip_device_signals: bool|null,
     *     private_data_deleted_at: string|null,
     *     consent_accepted_at: string|null,
     *     created_at: string,
     *     updated_at: string,
     *     reauth?: array{reference_verification_id: string|null, reference_verified_at: string|null},
     *     url: string
     * }|null
     */
    public function create(array $data, ?string $idempotencyKey = null): ?array
    {
        $response = $this->client->makeIdempotentRequest('POST', 'verifications', $data, $idempotencyKey);

        return $response->json();
    }

    /**
     * Get verification by ID. The same shape as create(), without `url`.
     *
     * @return array{
     *     id: string,
     *     external_id: string|null,
     *     external_metadata: array<string, mixed>|null,
     *     redirect_url: string|null,
     *     status: string,
     *     reason: string|null,
     *     duplicate_check: array{
     *         checked: bool,
     *         duplicate_count: int,
     *         duplicates: list<array{verification_id: string|null, external_id: string|null, similarity_score: float|null, verified_at: string|null}>
     *     },
     *     erasure: array{erased_at: string, scope: string, reason: string|null, requested_via: string|null}|null,
     *     privacy_mode: string,
     *     private_discard_media: bool|null,
     *     private_skip_device_signals: bool|null,
     *     private_data_deleted_at: string|null,
     *     consent_accepted_at: string|null,
     *     created_at: string,
     *     updated_at: string,
     *     reauth?: array{reference_verification_id: string|null, reference_verified_at: string|null},
     *     expected_details?: ExpectedDetails
     * }|null
     */
    public function find(string $id): ?array
    {
        $response = $this->client->makeRequest('GET', 'verifications/'.PathSegment::of($id, 'verification id'));

        return $response->json();
    }

    /**
     * List the workspace's verifications, newest first, each in the shape find() returns.
     *
     * `status` filters by one or more statuses: a comma-separated string, a list of strings,
     * or {@see VerificationStatus} cases (a list is sent comma-separated). The filter takes the
     * stored statuses; a verification reported as `documents_required` is stored as `started`.
     * `external_id` is an exact, case-sensitive match. `limit` is 1 to 100 (the API's default
     * is 20). A null entry, and an empty status list, is left out of the query.
     *
     * Page with `next_cursor`: pass it back as `cursor`, with the same filters, until it is
     * null. The query is signed as the API normalizes it (keys sorted, RFC 3986 encoding).
     *
     * @param  array{
     *     status?: string|VerificationStatus|list<string|VerificationStatus>|null,
     *     external_id?: string|null,
     *     limit?: int|null,
     *     cursor?: string|null
     * }  $query
     * @return array{
     *     data: list<array{
     *         id: string,
     *         external_id: string|null,
     *         external_metadata: array<string, mixed>|null,
     *         redirect_url: string|null,
     *         status: string,
     *         reason: string|null,
     *         duplicate_check: array{
     *             checked: bool,
     *             duplicate_count: int,
     *             duplicates: list<array{verification_id: string|null, external_id: string|null, similarity_score: float|null, verified_at: string|null}>
     *         },
     *         erasure: array{erased_at: string, scope: string, reason: string|null, requested_via: string|null}|null,
     *         privacy_mode: string,
     *         private_discard_media: bool|null,
     *         private_skip_device_signals: bool|null,
     *         private_data_deleted_at: string|null,
     *         consent_accepted_at: string|null,
     *         created_at: string,
     *         updated_at: string,
     *         reauth?: array{reference_verification_id: string|null, reference_verified_at: string|null}
     *     }>,
     *     next_cursor: string|null
     * }|null
     */
    public function list(array $query = []): ?array
    {
        $queryString = self::queryString($query);

        $response = $this->client->makeRequest('GET', $queryString === '' ? 'verifications' : "verifications?{$queryString}");

        return $response->json();
    }

    /**
     * Every verification the list call returns, page after page: `list($query)`, then `list()` with the
     * previous page's `next_cursor`, until it is null. Takes the same `$query` as list() (a `cursor` in
     * it is the place to start). Nothing is requested until the first item is asked for, and no page is
     * requested after the consumer stops. An empty page that carries a cursor is followed. A `next_cursor` the
     * same walk has already seen (the one just sent, or an earlier one: A, B, A) throws a ProofAgeException
     * instead of looping. Every call to iterate() is a new walk from the first page.
     *
     *
     * @param  array{
     *     status?: string|list<string>|null,
     *     external_id?: string|null,
     *     limit?: int|null,
     *     cursor?: string|null
     * }  $query
     * @return \Generator<int, array<string, mixed>>
     *
     * @throws ProofAgeException on a repeated cursor
     */
    public function iterate(array $query = []): \Generator
    {
        $key = 0;
        $seen = isset($query['cursor']) ? [$query['cursor'] => true] : [];

        while (true) {
            $page = $this->list($query);

            foreach ($page['data'] ?? [] as $verification) {
                yield $key++ => $verification;
            }

            $next = $page['next_cursor'] ?? null;

            if (! is_string($next) || $next === '') {
                return;
            }

            if (isset($seen[$next])) {
                throw new ProofAgeException("The API answered a next_cursor this walk has already seen ({$next}); stopping instead of looping for ever");
            }

            $seen[$next] = true;
            $query['cursor'] = $next;
        }
    }

    /**
     * Get current verification (if ID was set in constructor). The same shape as find().
     *
     * @return array{
     *     id: string,
     *     external_id: string|null,
     *     external_metadata: array<string, mixed>|null,
     *     redirect_url: string|null,
     *     status: string,
     *     reason: string|null,
     *     duplicate_check: array{
     *         checked: bool,
     *         duplicate_count: int,
     *         duplicates: list<array{verification_id: string|null, external_id: string|null, similarity_score: float|null, verified_at: string|null}>
     *     },
     *     erasure: array{erased_at: string, scope: string, reason: string|null, requested_via: string|null}|null,
     *     privacy_mode: string,
     *     private_discard_media: bool|null,
     *     private_skip_device_signals: bool|null,
     *     private_data_deleted_at: string|null,
     *     consent_accepted_at: string|null,
     *     created_at: string,
     *     updated_at: string,
     *     reauth?: array{reference_verification_id: string|null, reference_verified_at: string|null},
     *     expected_details?: ExpectedDetails
     * }|null
     */
    public function get(): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        return $this->find($this->verificationId);
    }

    /**
     * Accept consent for verification.
     *
     * `consent_version_id` and `text_sha256` come from WorkspaceResource::getConsent(). The
     * other fields are deprecated: the ProofAge widget sends them, they are not part of the
     * public API, and they will be removed from this shape in a future minor release.
     *
     * @param  array{
     *     consent_version_id: int,
     *     text_sha256: string,
     *     device?: array{platform?: string, screen?: string, language?: string, timezone?: string, hardware_concurrency?: int|float, device_memory?: int|float},
     *     in_app_browser?: string,
     *     camera_permission?: 'granted'|'denied'|'prompt'|'unsupported',
     *     camera_policy_allowed?: bool,
     *     in_iframe?: bool,
     *     referrer?: string
     * }  $data
     * @return array{consent_version_id: int, consent_accepted_at: string}|null
     */
    public function acceptConsent(array $data): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        $response = $this->client->makeRequest(
            'POST',
            "verifications/{$this->verificationSegment()}/consent",
            $data
        );

        return $response->json();
    }

    /**
     * Upload media for verification.
     *
     * `file` is sent as multipart. `side` and `document` are required when `type` is
     * `document`. `capture_resolution` and `device_info` are JSON-encoded strings;
     * `liveness_telemetry` is a JSON-encoded list of head-turn samples a capture widget
     * records, and is ignored when malformed. A null field is not sent and a boolean is
     * sent as 1 / 0.
     *
     * `file` may be a path, any \SplFileInfo (Illuminate\Http\UploadedFile and Symfony's
     * UploadedFile included; their client original name is used as the filename), or a
     * FilePart. A path that does not exist throws \InvalidArgumentException.
     *
     * `liveness_selfie` and the fields after `document` are deprecated: the ProofAge widget sends
     * them, they are not part of the public API, and they will be removed from this shape in a
     * future minor release. Upload a person's selfie as `selfie`.
     *
     * The API answers 200 with an empty body, so this returns null. A failed quality check
     * throws a ValidationException whose getErrorCode() names it (FACE_NOT_FOUND, ...).
     *
     * @param  array{
     *     file?: \SplFileInfo|FilePart|string,
     *     type: 'selfie'|'liveness_selfie'|'document',
     *     side?: 'front'|'back',
     *     document?: 'id'|'driver_license'|'passport'|'residence_permit',
     *     fingerprint?: string,
     *     head_turn_step?: int,
     *     capture_resolution?: string,
     *     device_info?: string,
     *     liveness_telemetry?: string
     * }  $data
     * @return array{}|null Always null: the API answers 200 with an empty body. The ?array
     *                      return type is kept so existing subclasses stay compatible.
     */
    public function uploadMedia(array $data): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        $files = [];
        $formData = $data;

        // Extract files from data
        if (isset($data['file'])) {
            $files['file'] = $data['file'];
            unset($formData['file']);
        }

        $this->client->makeRequest(
            'POST',
            "verifications/{$this->verificationSegment()}/media",
            $formData,
            $files
        );

        return null;
    }

    /**
     * Submit verification for processing.
     *
     * The API answers 200 with an empty body, so this returns null; the outcome arrives by
     * webhook or through get(). A verification that is not `started`, or lacks required
     * media, throws a ValidationException (`error.code`, e.g. MISSING_REQUIRED_MEDIA).
     *
     * @return array{}|null Always null: the API answers 200 with an empty body. The ?array
     *                      return type is kept so existing subclasses stay compatible.
     */
    public function submit(): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        $this->client->makeRequest(
            'POST',
            "verifications/{$this->verificationSegment()}/submit"
        );

        return null;
    }

    /**
     * Get sanitized document fields and source media for verification.
     *
     * `type` (passport, id, driver_license, residence_permit, other: an open set, so handle
     * other values) and `issuing_country` (ISO alpha-2, XK for Kosovo) and `issuing_subdivision` (the state or province of
     * issuance as a bare code, e.g. FL with US; null if unknown; filled today for US driving licences
     * and ID cards) are on every workspace.
     * Identity (KYC) workspaces get eleven `fields`; age workspaces get only first_name, last_name,
     * date_of_birth and document_number, the other seven keys being absent. `gender` is F, M or X
     * (X: the document states the sex is unspecified). `address` is the printed text as read,
     * not parsed, possibly with line breaks. Dates are YYYY-MM-DD.
     *
     * Media are ordered selfie, document_front, document_back; each is `{id, type, url}`.
     * Fetch the bytes with
     * downloadMedia() using `media[].id`; `url` is that endpoint's address and is
     * null when the media has been purged or has passed its retention window.
     *
     * @return array{
     *     document: array{type?: string|null, issuing_country?: string|null, issuing_subdivision?: string|null, fields: array{first_name: string|null, middle_name?: string|null, last_name: string|null, date_of_birth: string|null, gender?: string|null, nationality?: string|null, place_of_birth?: string|null, address?: string|null, document_number: string|null, issue_date?: string|null, expiry_date?: string|null}},
     *     media: list<array{id: string, type: 'selfie'|'document_front'|'document_back', url: string|null}>,
     *     meta: array{attempt_id: string|null}
     * }|null
     */
    public function document(): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        $response = $this->client->makeRequest(
            'GET',
            "verifications/{$this->verificationSegment()}/document"
        );

        return $response->json();
    }

    /**
     * Download one media file belonging to the verification.
     *
     * Streams the bytes from the ProofAge API under the same API key and HMAC
     * signature as every other call. `media[].url` from document() is this endpoint's
     * address; it needs the same signed request, so fetch it through this method.
     *
     * The media ID is `media[].id` from document(). Media that has been purged,
     * has passed its retention window, or does not belong to this verification
     * answers 404, which surfaces as a ProofAgeException.
     *
     * Do not assume the body fits in memory: with the bundled cURL transport it is
     * received into php://temp, which spills to disk past 2 MB, and never held as a
     * PHP string. Whether it is read lazily from the network depends on the
     * transport; cURL's easy interface receives it fully before returning.
     *
     * @param  string  $mediaId  Media UUID from document()
     * @return StreamInterface Body stream; do not assume it fits in memory
     */
    public function downloadMedia(string $mediaId): StreamInterface
    {
        return $this->mediaResponse($mediaId)->getBody();
    }

    /**
     * Download one media file straight to disk.
     *
     * Never holds the whole file in memory, so it stays safe as media grows. The bytes
     * are received into a temporary file next to $path and renamed over it only once
     * the API answered 2xx; on a transport failure or an error status nothing is left
     * at $path (and a previous file there is untouched), so a caller who does not
     * check never finds an error body or an empty file under the media's name.
     *
     * @param  string  $path  Absolute destination path
     * @return string The path written to
     */
    public function downloadMediaTo(string $mediaId, string $path): string
    {
        $this->mediaResponse($mediaId, $path);

        return $path;
    }

    private function mediaResponse(string $mediaId, ?string $sink = null): Response
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        return $this->client->makeStreamedRequest(
            'GET',
            "verifications/{$this->verificationSegment()}/media/".PathSegment::of($mediaId, 'media id'),
            $sink,
        );
    }

    /**
     * Get sanitized age estimation and gender result for verification.
     *
     * Gender value mapping: GENDER_FEMALE (0) means female, GENDER_MALE (1) means male.
     *
     * @return array{
     *     verification_id: string,
     *     attempt_id: string|null,
     *     age_threshold: array{
     *         minimum: int|null,
     *         passed: bool|null,
     *         confidence: float|null
     *     },
     *     gender: array{
     *         value: self::GENDER_FEMALE|self::GENDER_MALE|null,
     *         confidence: float|null
     *     }|null
     * }|null
     */
    public function estimation(): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        $response = $this->client->makeRequest(
            'GET',
            "verifications/{$this->verificationSegment()}/estimation"
        );

        return $response->json();
    }

    /**
     * Block the verification face for future AML checks.
     *
     * The API responds 204 No Content, so this returns null.
     *
     * `reason_code` classifies the block and is what blocklist reporting counts;
     * pass a {@see BlockFaceReasonCode} value whenever a
     * person made the decision. `reason` is free-text detail, truncated to 1000
     * characters rather than rejected.
     *
     * @param  array{reason?: string, reason_code?: string}|null  $data
     * @return array<string, mixed>|null Always null today: the API answers 204
     */
    public function blockFace(?array $data = null): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        $response = $this->client->makeRequest(
            'POST',
            "verifications/{$this->verificationSegment()}/blocked-face",
            $data ?? []
        );

        return $response->json();
    }

    /**
     * Irreversibly erase the verification's personal data: images, recordings, document
     * fields, analysis results and device data. The status, reason, dates, audit trail and the
     * fact of the erasure stay. No webhook is sent.
     *
     * Returns the verification in the shape find() returns, its `erasure` block filled
     * (`scope` `personal_data`, `requested_via` `customer`); afterwards document() reads null
     * fields and media without a `url`. Calling it again on an erased verification returns the
     * verification again and changes nothing.
     *
     * `reason_code` is required: pass an {@see ErasureReasonCode} value. `reason` is free-text
     * detail, at most 1000 characters, and is required when `reason_code` is `other`.
     *
     * Only `approved`, `declined`, `abandoned`, `expired` and live `review` verifications can be erased: any
     * other status throws a ValidationException with getErrorCode() VERIFICATION_NOT_FINAL, and
     * a missing or unknown `reason_code`, or `other` without a `reason`, throws one with
     * VALIDATION_ERROR. Another workspace's verification throws a ProofAgeException with
     * getCode() 403 and getErrorCode() VERIFICATION_MISMATCH.
     *
     * A ProofAgeException with getCode() 409 (VERIFICATION_PROCESSING: the decision was made a
     * moment ago and the pipeline is finishing; ERASURE_IN_PROGRESS: another erasure of it is
     * running) or 503 (ERASURE_FAILED: the storage deletes failed, nothing was erased) means
     * call again after the response's Retry-After, 3 seconds. The SDK does not repeat it: this
     * DELETE is retried only after a 429 or a connection that never reached the server, as a
     * POST is. 60 calls a minute per workspace.
     *
     * @param  array{reason_code: string, reason?: string|null}  $data
     * @return array{
     *     id: string,
     *     external_id: string|null,
     *     external_metadata: array<string, mixed>|null,
     *     redirect_url: string|null,
     *     status: string,
     *     reason: string|null,
     *     duplicate_check: array{
     *         checked: bool,
     *         duplicate_count: int,
     *         duplicates: list<array{verification_id: string|null, external_id: string|null, similarity_score: float|null, verified_at: string|null}>
     *     },
     *     erasure: array{erased_at: string, scope: string, reason: string|null, requested_via: string|null}|null,
     *     privacy_mode: string,
     *     private_discard_media: bool|null,
     *     private_skip_device_signals: bool|null,
     *     private_data_deleted_at: string|null,
     *     consent_accepted_at: string|null,
     *     created_at: string,
     *     updated_at: string,
     *     reauth?: array{reference_verification_id: string|null, reference_verified_at: string|null}
     * }|null
     */
    public function erasePersonalData(array $data): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        $response = $this->client->makeNonIdempotentRequest(
            'DELETE',
            "verifications/{$this->verificationSegment()}/personal-data",
            $data
        );

        return $response->json();
    }

    /**
     * Test workspaces only: finish the verification with the given outcome, without a person
     * going through the widget, so an integration's handling of each outcome can be tested end
     * to end. A verification nobody has opened is moved through `started` and `submitted`
     * first, so the outcome is the only decision webhooks are sent for. Works from `created`,
     * `started`, `submitted`, `review` and `resubmission_requested`.
     *
     * `reason` is a note kept with a `resubmission_requested` outcome in the verification's
     * history, at most 1000 characters; it is not the decision `reason` code.
     *
     * Nobody reads a document in a test workspace, so in a document check `approved`, `declined`
     * and `resubmission_requested` fill it with made-up values. `document` chooses values instead,
     * by the names document() returns; the ones left out stay made up. An age workspace takes
     * `type`, `issuing_country`, `issuing_subdivision`, `first_name`, `last_name`,
     * `date_of_birth` and `document_number`; a KYC workspace takes all of them. It is refused for a
     * check that reads no document, and with `review` unless the verification has
     * `expected_details` and the document would send it to review (a rehearsed mismatch). Countries are ISO 3166-1 alpha-2, dates
     * are `YYYY-MM-DD`.
     *
     * Returns the verification in the shape find() returns. A live workspace throws a
     * ProofAgeException with getCode() 403 and getErrorCode() TEST_WORKSPACE_ONLY; a verification
     * already in a final status throws a ValidationException with getErrorCode() INVALID_STATUS.
     *
     * @param  array{
     *     status: 'approved'|'declined'|'review'|'resubmission_requested',
     *     reason?: string|null,
     *     document?: array{
     *         type?: 'passport'|'id'|'driver_license'|'residence_permit'|'other'|null,
     *         issuing_country?: string|null,
     *         issuing_subdivision?: string|null,
     *         first_name?: string|null,
     *         middle_name?: string|null,
     *         last_name?: string|null,
     *         date_of_birth?: string|null,
     *         gender?: 'F'|'M'|'X'|null,
     *         nationality?: string|null,
     *         place_of_birth?: string|null,
     *         address?: string|null,
     *         document_number?: string|null,
     *         issue_date?: string|null,
     *         expiry_date?: string|null
     *     }
     * }  $data
     * @return array{
     *     id: string,
     *     external_id: string|null,
     *     external_metadata: array<string, mixed>|null,
     *     redirect_url: string|null,
     *     status: string,
     *     reason: string|null,
     *     duplicate_check: array{
     *         checked: bool,
     *         duplicate_count: int,
     *         duplicates: list<array{verification_id: string|null, external_id: string|null, similarity_score: float|null, verified_at: string|null}>
     *     },
     *     erasure: array{erased_at: string, scope: string, reason: string|null, requested_via: string|null}|null,
     *     privacy_mode: string,
     *     private_discard_media: bool|null,
     *     private_skip_device_signals: bool|null,
     *     private_data_deleted_at: string|null,
     *     consent_accepted_at: string|null,
     *     created_at: string,
     *     updated_at: string,
     *     reauth?: array{reference_verification_id: string|null, reference_verified_at: string|null},
     *     expected_details?: ExpectedDetails
     * }|null
     */
    public function setTestOutcome(array $data): ?array
    {
        if (! $this->verificationId) {
            throw new \InvalidArgumentException('Verification ID is required');
        }

        $response = $this->client->makeRequest(
            'POST',
            "verifications/{$this->verificationSegment()}/test-outcome",
            $data
        );

        return $response->json();
    }

    /**
     * The query string of list(): null entries and empty lists left out, a list (status)
     * comma-separated, a VerificationStatus as its value. The Client normalizes and signs it.
     *
     * @param  array<string, mixed>  $query
     */
    private static function queryString(array $query): string
    {
        $params = [];

        foreach ($query as $key => $value) {
            if (is_array($value)) {
                $value = implode(',', array_map(
                    static fn (mixed $item): string => $item instanceof \BackedEnum ? (string) $item->value : (string) $item,
                    $value,
                ));

                if ($value === '') {
                    continue;
                }
            } elseif ($value instanceof \BackedEnum) {
                $value = (string) $value->value;
            } elseif (is_bool($value)) {
                $value = $value ? '1' : '0';
            }

            if ($value === null) {
                continue;
            }

            $params[$key] = $value;
        }

        return http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }
}
