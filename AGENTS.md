# ProofAge PHP SDK — API contract for agents

Implements ProofAge SDK standard v3 ([the standard](https://github.com/ProofAge/sdk-standard/tree/v3), also `Client::STANDARD_VERSION`). Its conformance fixtures are vendored in `tests/sdk-standard/` and run by `tests/Standard/`; every kind runs, none is skipped, including `pagination.iterate`.

This package wraps the ProofAge v1 HTTP API. Methods on `$client->workspace()`,
`$client->verifications($id)` and `$client->webhookSubscriptions()` (`ProofAge\Sdk\Client`) return
decoded JSON as `array|null`.
The exact request and response shape of every method is below and in the `@param`/`@return`
PHPDoc on `src/Resources/`. A machine-readable spec ships at `resources/openapi.json`
(authoritative for endpoints and request bodies; it describes most responses too, and
`tests/ApiContractTest.php` checks the top-level fields below against it wherever it does).
A single object is never wrapped in `data`; the two list endpoints answer `{ data: [...] }`. This SDK is the
single source of truth for endpoint paths and request shapes; `proofage/laravel-client` is
an integration layer on top of it.

All requests send `X-API-Key`, `X-Timestamp` and `X-HMAC-Signature` to `{base_url}/{version}/{path}`, plus
`X-ProofAge-Sdk: php/{Client::VERSION}` (a wrapper's `sdk_tokens` go first, e.g.
`laravel/0.9.0 php/0.3.0`) and, unless one is set, `User-Agent: ProofAge-PHP/{version} (PHP {PHP_VERSION})`;
neither is signed. The
`base_url` config key defaults to `https://api.proofage.net`; a trailing `/{version}` on it is
ignored, because the client appends the version itself; `version` defaults to `v1`.

Runtime: needs ext-curl with `curl_exec()` enabled for the default transport (otherwise `new Client()` throws a
`ProofAgeException` naming `Psr18HttpClient`, which works without curl). The `ca_bundle` config key points the bundled
transport at a CA file or directory; a TLS/CA failure (cURL errors 51, 58, 59, 60, 77, 83) is a non-retryable
`TransportException` with `requestMayHaveBeenSent() === false`. Register `pushMiddleware()` / `onRequest()` once where the
client is built, with a name: the same name replaces the entry, so a long-lived worker does not stack copies. For
serverless hosts set `timeout` 8, `retry_attempts` 2 and `retry_after_cap` 0 or a few seconds (the default worst case is about 210 seconds: 3 attempts of 30 seconds = 90, plus (attempts - 1) = 2 Retry-After waits of up to the 60-second cap = 120; the uncounted resends after a 401 REPLAYED_REQUEST or TIMESTAMP_OUT_OF_RANGE can add one more request each).

## Auth / HMAC

- `X-API-Key`: workspace API key (plaintext; the server SHA256-hashes it).
- `X-Timestamp`: the current Unix time in seconds, read on **every attempt** (a retry is re-signed
  with a fresh one). The API accepts it within 300 seconds of its own clock and accepts a
  timestamped request other than `GET`/`HEAD` once: the same signature a second time is
  `401 REPLAYED_REQUEST`. A workspace may require it (`401 TIMESTAMP_REQUIRED` without); the SDK
  always sends it. Keep the host clock right: `401 TIMESTAMP_OUT_OF_RANGE` means it is not.
- `X-HMAC-Signature`: hex HMAC-SHA256 with the workspace secret key over a canonical string, which
  starts with `{X-Timestamp}.` (the legacy canonical string below follows the dot; without the
  header the API still verifies the legacy string alone, which this SDK no longer sends):
  - JSON / no-file requests: `METHOD + /{version}/{path} + rawJsonBody`.
  - Multipart (file) requests: `METHOD/{version}/{path}\n{sorted fields as RFC3986 query}\n{comma-joined sorted sha256(file) hashes}`.
  - When the request carries a query string, the signed path is `/{version}/{path}?{query}` with
    the query **normalized, not passed through**, exactly as the server normalizes it before
    verifying (Symfony `Request::normalizeQueryString()`: parse, `ksort` the top-level keys once,
    rebuild with `http_build_query(..., PHP_QUERY_RFC3986)`). `ProofAge\Sdk\Signing\Signer::normalizeQueryString()`
    implements this and sends the same normalized string in the URL. `GET /verifications`
    (`list()`) is the one endpoint that takes query parameters: `list(['status' => ['approved', 'declined'], 'limit' => 50])`
    is sent and signed as `GET/v1/verifications?limit=50&status=approved%2Cdeclined`.
- `ProofAge\Sdk\Signing\Signer` is the only implementation of both canonical forms. They are
  pinned by the golden vectors in `resources/hmac-vectors.json`, which ship in the dist so the
  server's test suite can execute the same fixture. A change to either format is a change to that
  fixture first, in a reviewed commit.

## Endpoints

### GET /workspace — `$client->workspace()->get()`
Request: none.
Response: `{ id: string, name: string, flow_type: string, mode: string, age_mode: string|null, age_threshold: int|null, verification_type: string, redirect_url: string|null, webhook_url: string|null, webhook_include_document_data: bool, allow_expired_documents: bool, allow_duplicate_accounts: bool, privacy_mode: string, private_discard_media: bool|null, private_skip_device_signals: bool|null }`. `webhook_include_document_data: false` means webhooks to `webhook_url` leave out `document`, `fingerprint_signals` and `manual_moderation.performed_by`, and no `data.updated` is sent there. `privacy_mode` is `private` or `protected`. `private_discard_media: true` means photos, video and document data are deleted right after the decision; `private_skip_device_signals: true` means no device fingerprint, IP address or device data is collected; both are `null` in Protected mode. Read-only: the settings are changed in the console or through the MCP server.

### GET /consent — `$client->workspace()->getConsent()`
Request: none.
Response: `{ id: int, version: int, text_sha256: string, url: string }` (`version` is informational: accept consent with `id` and `text_sha256`)

### POST /verifications — `$client->verifications()->create($data)`
Request: `{ callback_url?: url(<=2048), external_id?: string(<=255), external_metadata?: object, metadata?: object, reference_verification_id?: uuid, expected_details?: object }`; `reference_verification_id` makes the session a **face re-verification** (see below).
Response: `201 { id: string, external_id: string|null, external_metadata: object|null, redirect_url: string|null, status: string, reason: string|null, duplicate_check: { checked: bool, duplicate_count: int, duplicates: [ { verification_id: string|null, external_id: string|null, similarity_score: float|null, verified_at: string|null } ] }, erasure: { erased_at: string, scope: string, reason: string|null, requested_via: string|null }|null, privacy_mode: string, private_discard_media: bool|null, private_skip_device_signals: bool|null, private_data_deleted_at: string|null, consent_accepted_at: string|null, created_at: string, updated_at: string, reauth?: { reference_verification_id: string|null, reference_verified_at: string|null }, url: string }` (`reauth` only on a face re-verification; every other verification has no `reauth` key, so test with `isset()` or `array_key_exists()`)
`callback_url` is where the person's browser goes when they finish (returned as `redirect_url`, falling back to the workspace's redirect URL); it is **not** a webhook target. `url` is the link the person opens. `duplicate_count` counts every face match; `duplicates` may be shorter. `erasure` is null until the personal data is erased.
Privacy (always present): `privacy_mode`, `private_discard_media` and `private_skip_device_signals` as on the workspace, with the values the verification was created with. `private_data_deleted_at` is when Private mode finished deleting the photos, video and document data, normally within a minute of the final status; `null` until then, and always `null` in Protected mode and when `private_discard_media` is `false`. The decision webhook is sent first, so a read from your webhook handler can still get `null`: read again a minute later. This deletion does not set `erasure`, because it is not an erasure. If you erase the data first, `erasure` is set and the date stays `null`.
`expected_details` (**Identity (KYC) workspaces only**) is the name and date of birth you expect, compared with the ID document: `{ first_name?, last_name?, full_name?, date_of_birth? }`. Send `first_name` with `last_name`, or `full_name` (not both); `date_of_birth` (`YYYY-MM-DD`, past) alone or with either. Refusals: `401 MISSING_SIGNATURE` for an unsigned request (the client always signs); `422` with `errors` under `expected_details` for another workspace type, a face re-verification, an empty object, an unknown field or a half name. The create response and `list()` do not repeat it. `find()` / `get()`, `setTestOutcome()` and the webhooks carry `expected_details` (the key is absent when none was sent): `{ result, fields: { <each field you sent>: { result, expected, document } } }`. `result` is `match`, `partial` (approved: one of two surnames, or an initial), `mismatch` or `not_compared`, and `null` until a document is compared; the overall one is the worst. `expected` and `document` are `null` after erasure or the retention period, and absent from a webhook without document data. A mismatch never overrides a failed check. When the other checks pass, a mismatch gives `review` (default), `declined` or `approved`, by the workspace setting; `not_compared` gives `review` or `approved`, never `declined`. The `reason` is `expected_details.name.mismatch`, `expected_details.date_of_birth.mismatch` or `expected_details.not_compared`. A live `review` waits for your team (console **Needs review**, or the MCP server) after the person has seen the final screen: act on the webhook.
Idempotency: every call sends an `Idempotency-Key` (a fresh UUID v4, reused by the SDK's own retries); pass your own as the second argument, `create($data, idempotencyKey: 'order-42')` (1 to 255 printable ASCII characters, anything else throws `\InvalidArgumentException`). See *Idempotency* below.
Errors: `402` `{ code: "PAYMENT_METHOD_REQUIRED", message, free_verifications_remaining, trial_ends_at, trial_active }` (flat, not nested under `error`); and, only when `reference_verification_id` is sent, the refusals under *Face re-verification*.

### Face re-verification — `$client->verifications()->create([..., 'reference_verification_id' => $id])`
Confirms that the person is the one who passed an earlier ID verification. Create the session with `reference_verification_id`: the `id` of an **approved, document-based verification of the same workspace** (a KYC, or an age verification done with a document; not an age estimation by selfie, not another re-verification). The person opens `url` and takes a selfie with the workspace's liveness check; no document is asked for. The selfie is compared 1:1 with the face of the reference verification and decided automatically: `approved` when it is the same person (ProofAge applies its own threshold, which is not exposed), `declined` with reason `reference.face.mismatch` when it is not, `declined` with `reference.unavailable` when the reference was erased or reversed in the meantime. There is no manual review of a re-verification. Liveness and anti-spoof reasons are the usual `selfie.*` ones.
- Not billed, in live workspaces too. The request must be HMAC-signed (the client always signs). The person completes it in the hosted page only: `POST .../consent`, `.../media` and `.../submit` answer `409 REAUTH_HOSTED_ONLY` for such a session, so this SDK's headless capture methods do not apply.
- The result is in the webhook and in `find()` / `list()` as `reauth: { reference_verification_id, reference_verified_at }`. `reference_verified_at` is when the reference was approved. Nothing of the reference's document is returned: the webhook's `document` fields are all `null`, and there is no `fingerprint_signals`. Webhook subscriptions (Zapier-style) never receive re-verifications; the workspace webhook URL does.
- In a **test** workspace nothing is analysed: the reference need not hold a face, the session goes to `review` on submit like any test session, and `setTestOutcome()` decides it. No similarity or score is produced or returned.
- `external_id`, `external_metadata`, `metadata` and `callback_url` work as on any session; `external_id` is yours and is not compared with the reference's.
- Refusals when `reference_verification_id` is sent (all `{ error: { code, message } }`): `401 MISSING_SIGNATURE` (unsigned), `404 REFERENCE_VERIFICATION_NOT_FOUND` (not in this workspace; the answer is the same when it exists in another one), `422 REFERENCE_NOT_APPROVED`, `422 REFERENCE_NOT_SUPPORTED` (not a document verification), `422 REFERENCE_UNAVAILABLE` (the reference was erased, or its face data was deleted at the end of its retention period), `429 REAUTH_RATE_LIMITED` (more than 10 re-verifications of one reference in a rolling 24 hours). The 422 ones are a `ValidationException`; read `getErrorCode()`. `429 REAUTH_RATE_LIMITED` clears over 24 hours: the SDK raises it at once as `RateLimitException` with `retryAfter` null, on every method; try again later.

### GET /verifications — `$client->verifications()->list($query)`
Request: query `{ status?: string|VerificationStatus|list<string|VerificationStatus>, external_id?: string, limit?: int(1..100, default 20), cursor?: string }`. A status list is sent comma-separated; a null entry and an empty list are left out.
Response: `{ data: [ <the find() shape> ], next_cursor: string|null }`, newest first.
`status` filters on the stored statuses (`created`, `started`, `submitted`, `resubmission_requested`, `approved`, `declined`, `abandoned`, `expired`, `review`); a verification reported as `documents_required` is stored as `started`, and `documents_required` itself is refused with a 422. `external_id` is an exact, case-sensitive match. Page by passing `next_cursor` back as `cursor` with the same filters until it is `null`, or let `$client->verifications()->iterate($query)` do it: a generator over every item (consecutive integer keys), lazy, taking the same `$query` as `list()`, that follows an empty page with a cursor and throws a `ProofAgeException` if the API answers a `next_cursor` the walk has already seen (instead of looping for ever). Each `iterate()` call is a new walk from the first page.

### GET /verifications/{verification} — `$client->verifications($id)->find($id)` / `->get()`
Request: none.
Response: same as create **without** `url`.

### POST /verifications/{verification}/consent — `$client->verifications($id)->acceptConsent($data)`
Request: `{ consent_version_id: int, text_sha256: string(64 hex) }`: the `id` and `text_sha256` from `getConsent()`.
Response: `{ consent_version_id: int, consent_accepted_at: string }`

### POST /verifications/{verification}/media — `$client->verifications($id)->uploadMedia($data)` (multipart)
Request: `{ file: path|\SplFileInfo|FilePart, type: "selfie"|"document", side?: "front"|"back" (req. if type=document), document?: "id"|"driver_license"|"passport"|"residence_permit" (req. if type=document) }`
Response: `200` with an **empty body**; the method returns `null`. Requires consent accepted first. A `file` path that does not exist throws `\InvalidArgumentException` before anything is sent. A null field is not sent and a boolean is sent as `1`/`0`, so the multipart signature holds.
Errors: `422 { code, message }` (flat) when the image fails a quality check — `FACE_NOT_FOUND` and the other quality codes, `MAX_ATTEMPTS_REACHED`; `500 { code: "VALIDATION_SERVICE_UNAVAILABLE", message }`; `422 { message, errors }` for invalid fields.

### POST /verifications/{verification}/submit — `$client->verifications($id)->submit()`
Request: none.
Response: `200` with an **empty body**; the method returns `null`. The outcome arrives by webhook or through `get()`.
Error: `422 { error: { code, message } }` when the verification is not `started` or required media is missing (e.g. `MISSING_REQUIRED_MEDIA`).

### GET /verifications/{verification}/document — `$client->verifications($id)->document()`
Request: none.
Response: `{ document: { type?: string|null, issuing_country?: string|null, issuing_subdivision?: string|null, fields: { first_name: string|null, middle_name?: string|null, last_name: string|null, date_of_birth: string|null (YYYY-MM-DD), gender?: string|null, nationality?: string|null, place_of_birth?: string|null, address?: string|null, document_number: string|null, issue_date?: string|null (YYYY-MM-DD), expiry_date?: string|null (YYYY-MM-DD) } }, media: [ { id: string, type: "selfie"|"document_front"|"document_back", url: string|null } ], meta: { attempt_id: string|null } }`. `url` is the download endpoint for that media, null when it has been purged or is past retention; fetch the bytes with `downloadMedia(media[].id)`.

Document semantics. `null` means the field was not read or is not printed on that document (a passport has no address, many cards print no place of birth, the German identity card prints no sex). `type` is an open set (`passport`, `id`, `driver_license`, `residence_permit`, `other`): handle unknown values; `other` is a readable document that is not an identity card, passport, driving licence or residence permit, such as a health insurance card; `id` is the same value the upload endpoint takes. `issuing_subdivision` is the state or province of issuance as a bare code (`FL` with `US`; up to three uppercase letters or digits) or `null`: `null` when `issuing_country` is, filled today for US driving licences and ID cards, present on every workspace, and kept after erasure. `issuing_country` and `nationality` are ISO 3166-1 alpha-2 (`XK` for Kosovo) and can differ, for example on a residence permit. `gender` is `F`, `M` or `X`; `X` means the document states that the sex is unspecified, and `gender` is `null` on a Mexican voter card or driving licence created before 20 August 2026 17:00 UTC. `date_of_birth`, `issue_date` and `expiry_date` are `YYYY-MM-DD`: a document that prints only the month or year of expiry reports the last day of that period, a partially printed birth or issue date is `null`, and a permanent document (for example `PERMANENTE`) has a `null` `expiry_date`. `place_of_birth` is the printed text. `address` is the printed text as read (trimmed, `null` when empty, not parsed, may contain line breaks). Age workspaces receive only `type`, `issuing_country` and `first_name`, `last_name`, `date_of_birth`, `document_number`; the other seven keys are absent, not `null`.

### GET /verifications/{verification}/media/{media} — `$client->verifications($id)->downloadMedia($mediaId)`
Request: none. `{media}` is `media[].id` from document().
Response: the image bytes, `Content-Type` from the file (e.g. `image/jpeg`). The SDK sends `Accept: application/json, */*;q=0.8` so a 403/404 comes back as JSON. `downloadMedia()` returns a PSR-7 `StreamInterface`; `downloadMediaTo($mediaId, $path)` streams to disk and returns the path. Downloads do not retry HTTP failures — 429 included — because they run from a queue whose backoff owns the wait; `download_retry_attempts` (default 1 = no retry) is an opt-in extension beyond standard v1: raised, it retries only a connection failure before the request left (DNS, connection refused, TLS handshake), never a timeout or a failure mid-body. Error: `404 { error: { code: "MEDIA_NOT_FOUND", message } }` when the media is purged, past retention, or not part of this verification. `url` is null when the media has been purged or is past retention, so check it before downloading rather than treating a 404 as normal.

### GET /verifications/{verification}/estimation — `$client->verifications($id)->estimation()`
Request: none.
Response: `{ verification_id: string, attempt_id: string|null, age_threshold: { minimum: int|null, passed: bool|null, confidence: float|null }, gender: { value: 0|1|null, confidence: float|null }|null }` (gender value: 0=female, 1=male).

### POST /verifications/{verification}/blocked-face — `$client->verifications($id)->blockFace($data)`
Request: `{ reason_code?: string, reason?: string(<=1000) }`.
Response: `204 No Content` (method returns `null`).

### DELETE /verifications/{verification}/personal-data — `$client->verifications($id)->erasePersonalData($data)`
Irreversibly erases the verification's personal data: images, recordings, document fields, analysis results and device data. The status, reason, dates, audit trail and the fact of the erasure stay. No webhook is sent. Afterwards `find()` carries `erasure: { erased_at, scope: "personal_data", reason, requested_via: "customer" }`, `document()` returns `null` fields and every media item with `url: null`, and the media download answers 404.
Request: `{ reason_code: "data_subject_request"|"customer_request"|"retention_policy"|"test_data"|"other" (ProofAge\Sdk\Enums\ErasureReasonCode), reason?: string|null(<=1000) }`. `reason` is required when `reason_code` is `other`.
Response: the find() shape. A repeat call on an erased verification answers `200` with it again and changes nothing.
Only `approved`, `declined`, `abandoned`, `expired` and live `review` verifications can be erased (an erased review can then only be declined). Errors: `422 { error: { code: "VERIFICATION_NOT_FINAL", message } }` for any other status (`ValidationException`); `422 { error: { code: "VALIDATION_ERROR", message }, errors }` for a missing or unknown `reason_code` or `other` without a `reason` (`ValidationException`, `getErrors()` has the fields); `403 { error: { code: "VERIFICATION_MISMATCH", message } }` for another workspace's verification; `409 { error: { code: "VERIFICATION_PROCESSING" | "ERASURE_IN_PROGRESS", message } }` with `Retry-After: 3`: the decision was made a moment ago and the pipeline is finishing, or another erasure of it is running; `503 { error: { code: "ERASURE_FAILED", message } }` with `Retry-After: 3`: the storage deletes failed and were rolled back, nothing was erased, safe to call again. The SDK does not retry a 409 or a 503 (nor a 5xx or a timeout): call again after about 3 seconds. Limited to 60 calls a minute per workspace (a 429 is retried).

### POST /verifications/{verification}/test-outcome — `$client->verifications($id)->setTestOutcome($data)`
Request: `{ status: "approved"|"declined"|"review"|"resubmission_requested", reason?: string|null(<=1000), document?: { type?: "passport"|"id"|"driver_license"|"residence_permit"|"other"|null, issuing_country?, issuing_subdivision?, first_name?, middle_name?, last_name?, date_of_birth?, gender?: "F"|"M"|"X"|null, nationality?, place_of_birth?, address?, document_number?, issue_date?, expiry_date? } }` (other `document` values: `string|null`; countries ISO 3166-1 alpha-2, dates `YYYY-MM-DD`). `reason` is a note kept with a `resubmission_requested` outcome in the verification's history, not the decision `reason` code.
In a document check `approved`, `declined` and `resubmission_requested` fill the document with made-up values (a plain `review` leaves it empty), which `document()` and webhooks carry. `document` chooses values instead; those left out stay made up. An age workspace takes `type`, `issuing_country`, `issuing_subdivision`, `first_name`, `last_name`, `date_of_birth`, `document_number`; a KYC workspace takes all. It is refused for a check that reads no document, and with `review` unless the verification has `expected_details` and the document would send it to review: that is how to rehearse a mismatch (`422` otherwise).
Response: the find() shape, with the new status (a face re-verification carries its `reauth` block).
Test workspaces only: finishes the verification without a person going through the widget, so an integration's handling of each outcome can be tested end to end, webhooks included. A verification nobody has opened is moved through `started` and `submitted` first, so the outcome is the only decision webhooks are sent for. Works from `created`, `started`, `submitted`, `review` and `resubmission_requested`.
Errors: `403 { error: { code: "TEST_WORKSPACE_ONLY", message } }` on a live workspace; `422 { error: { code: "INVALID_STATUS", message } }` when the verification is already final; `422 { message, errors }` for invalid fields.

### POST /webhook-subscriptions — `$client->webhookSubscriptions()->create($data)`
Request: `{ url: url(http/https, <=2048, public), statuses?: list<"approved"|"declined"|"resubmission_requested"|"review"|"abandoned"|"expired">|null, include_document_data?: bool (default false) }`.
Response: `201 { id: string, url: string, statuses: string[]|null, include_document_data: bool, created_at: string }`. `statuses` is `null` when the subscription receives every decision status.
Idempotency: like `verifications()->create()`, `create($data, $idempotencyKey = null)` sends an `Idempotency-Key`.
A subscription (REST hook, e.g. Zapier) receives the decision webhooks in addition to the workspace webhook URL; see "Outbound webhook" below. A workspace can have up to 50. A private, local or cloud-metadata URL is refused.
Errors: `422 { error: { code: "WEBHOOK_SUBSCRIPTION_LIMIT", message } }` when the workspace already has 50; `422 { message, errors }` for invalid fields.

### GET /webhook-subscriptions — `$client->webhookSubscriptions()->list()`
Request: none.
Response: `{ data: [ { id: string, url: string, statuses: string[]|null, include_document_data: bool, created_at: string } ] }`, newest first, not paginated.

### DELETE /webhook-subscriptions/{subscription} — `$client->webhookSubscriptions()->delete($id)`
Request: none.
Response: `204 No Content`; the method returns `void`. Deliveries already queued are not sent.
Error: `404 { message: "Resource not found" }` when the id is not one of the workspace's subscriptions.

## Idempotency

Only `POST /verifications` and `POST /webhook-subscriptions` take an `Idempotency-Key` (1 to 255 printable ASCII characters); the SDK sends it on exactly those two and on nothing else.

- The same key with the same request within 24 hours replays the first response, with the header `Idempotent-Replayed: true`. `X-Timestamp` is ignored when requests are compared, so a re-signed retry matches.
- The same key with a different request: `409 IDEMPOTENCY_KEY_REUSED` (a `ProofAgeException`; not retried). Use a new key for a new request.
- The same key while the first request is still running: `409 IDEMPOTENCY_KEY_IN_PROGRESS` with `Retry-After: 1`. The SDK retries it after exactly its `Retry-After`, up to `retry_after_cap` (60 seconds by default); above the cap it throws `ConflictException`.
- A malformed key: `400 IDEMPOTENCY_KEY_INVALID`. The SDK checks the key first and throws `\InvalidArgumentException`.
- Only responses below 500 are stored: a 5xx is not replayed, the key is free to use again.
- To make a retry of your own call safe, store a key with your order and pass it every time; without one each call to `create()` is a new logical request.

## Retries

`GET` and `HEAD` requests are retried (`retry_attempts`, default 3) after a transport failure, a 408, a 429, or a
3xx/5xx. Only these two methods are idempotent by method: a `DELETE` is retried as a `POST` is, so
`webhookSubscriptions()->delete()` is no longer retried after a 5xx or a timeout (if you are unsure it went through,
call it again: a deleted subscription answers 404). A `POST` or `DELETE` is retried only when repeating it cannot
make the server act twice: a connection failure before the request was sent
(`TransportException::requestMayHaveBeenSent()` is false) or a 429. A 5xx, a 408 or a timeout on a `POST` is
thrown at once. `erasePersonalData()` is a `DELETE` that follows exactly those rules and nothing more: after a 429 or
a request that never left it is retried; a 409, a 503, any other 5xx and a timeout are thrown at once, because the
erasure may already have happened.

A 429 is retried on every method, `GET` included. With a readable `Retry-After` (whole seconds, 1 to 9 digits) the SDK
waits exactly that long (`retry_delay` is neither added nor a floor); without one, or with one that is not whole seconds
(an HTTP date, `1.5`, `-1`), it backs off by `retry_delay`. **The cap:** a `Retry-After` at or below `retry_after_cap`
(seconds, default 60, `0` allowed) is waited out; above it the call ends at once in `RateLimitException` whose
`retryAfter` is the wait. In code that serves a request, or a job with a short timeout, lower the cap or catch `RateLimitException` and use `retryAfter`. A cap of `0` stops the `Retry-After` waits only (a `Retry-After: 0` still waits 0 seconds); a 429 with no readable `Retry-After` is still retried after `retry_delay`. To fail fast on every 429 set `retry_attempts` to 1. The most a call can hold a process on a 429 with the defaults is (attempts - 1) × cap = 120 seconds. `429 REAUTH_RATE_LIMITED` is raised at once on every method
with `retryAfter` null.

The exception to the `POST` rules is a `POST` that carries an `Idempotency-Key`, which is `verifications()->create()`
and `webhookSubscriptions()->create()`: it is retried like a `GET` (a transport failure, a 408, a 429, a 5xx), plus a
`409 IDEMPOTENCY_KEY_IN_PROGRESS` after its `Retry-After` (up to the cap). The key is the same on every attempt; the
`X-Timestamp` and the signature are new on each.

One more rule applies to every non-`GET` request, whatever its method and whether or not it carries a key. The
signature covers whole seconds, so two byte-identical requests signed in the same second (two creates with
the same body) share one, and the API refuses the second with `401 REPLAYED_REQUEST` before processing it. The
SDK waits until the clock reaches the next whole second, signs the request again with a new `X-Timestamp`
(everything else, the `Idempotency-Key` included, unchanged) and resends it **once**, on a request other than `GET`. That resend does not
count against `retry_attempts`; a second `REPLAYED_REQUEST` is thrown as a `ProofAgeException`. A `GET` is never
verified for replay, so it is never resent for it.

Two more rules come from the timestamp. **Clock skew:** a host clock more than 300 seconds off the API's fails every
call with `401 TIMESTAMP_OUT_OF_RANGE`. When that answer has a parseable `Date` header, the client takes the
server's time from it (the offset is kept and used for every later request of that client), signs the request again
and resends it **once**, any method, with the same `Idempotency-Key`, outside `retry_attempts`. Without a `Date`
header, or on a second refusal, the `ProofAgeException` is thrown; fix the host clock. **Same second:** before any
re-attempt of a non-`GET`/`HEAD` request (a retry, or either resend above) the SDK waits until the clock is past the
timestamp of the previous attempt, so the re-attempt is never signed with the same bytes; that wait replaces the
wait of the retry when it is longer, it is not added to it, so a `Retry-After` wait on a non-`GET` request can run up to 1.1 seconds over. A `POST` is retried on a 5xx or a timeout only when
the SDK itself set the `Idempotency-Key` (the two creates): a header a middleware adds to another request changes
nothing. Give two deliberate identical creates different bodies
(`external_id`) or send them a second apart if you want to avoid the one-second wait.

## Enums

- `status`: one of `created`, `started`, `submitted`, `resubmission_requested`, `approved`, `declined`, `abandoned`, `expired`, `review`, `documents_required` — the `ProofAge\Sdk\Enums\VerificationStatus` cases. `documents_required` is reported by the API while the latest attempt waits for document photos; it is not stored on the verification. Map the field with `VerificationStatus::tryFrom()`, not `from()`: `null` means a status this SDK version does not know, to be handled, not asserted. The enum is generated from `x-proofage` of the bundled spec and has `isFinal()`, `isApproved()` and `needsResubmission()`; `VerificationStatus::filterable()` and `subscribable()` list what the list filter and a webhook subscription offer. They are offers: `list()` and `create()` pass any other string through unchanged and the API is the judge.
- `reason_code` (request field on `erasePersonalData`, required): one of `data_subject_request` (the verified person asked for their data to be erased), `customer_request` (you are erasing it on your own initiative), `retention_policy` (your retention window elapsed), `test_data` (a test or synthetic session), `other` (explain in `reason`, which is then required) — the `ProofAge\Sdk\Enums\ErasureReasonCode` cases.
- `reason_code` (request field on `blockFace`): one of `presentation_attack` (spoof: screen, print or mask), `fraudulent_document` (forged, edited, or not a real document), `scam_or_abuse` (identity may be genuine — blocked for behaviour on your platform), `underage`, `other` (explain in `reason`) — the `ProofAge\Sdk\Enums\BlockFaceReasonCode` cases. Optional over the API, mandatory in the ProofAge consoles: send it whenever a person made the decision, or the block cannot be told apart from an automated one in reporting.
- `reason` (on every status; null when there is none, a `resubmission_requested` without a reason included): a `ProofAge\Sdk\Enums\VerificationReason` case, generated from `x-proofage.reasons` of the bundled spec. `outcome()` is `declined`, `resubmission` or `review` (`VerificationReason::OUTCOME_DECLINED`, `OUTCOME_RESUBMISSION`, `OUTCOME_REVIEW`) and `scope()` says what the reason is about. The API adds codes without an SDK release: look one up with `VerificationReason::tryFrom($code)`, which returns null for a code this SDK version does not know, to be handled, not asserted. `ProofAge\Sdk\Enums\WebhookReason` is deprecated: use `VerificationReason::tryFrom($reason)?->scope() === 'aml'`.

## Errors

| Kind | When | Carries |
| --- | --- | --- |
| bad request | 400 | error code |
| authentication | 401 | error code |
| payment required | 402 | error code |
| permission | 403 | error code |
| not found | 404 | error code |
| conflict | 409 | error code |
| validation | 422 | field errors, and the error code when the body has one |
| rate limit | 429 | the wait from `Retry-After`, in seconds, or nothing when the API sent none; the error code when the body has one |
| server | 5xx | status, and the error code when the body has one |
| network / timeout | no HTTP response | the underlying error as its cause |
| webhook verification | rejected webhook | reason code |

Every kind, the webhook verification error included, descends from the SDK's one base error, so catching the base catches them all. A failure below HTTP is always wrapped in the network kind, with the original error kept as its cause.

The error code is the API's machine-readable `code`, for example `INVALID_SIGNATURE`. The API adds codes without an SDK release: branch on the ones you know and handle the rest by kind.

A 429 whose `Retry-After` is at most the cap (60 seconds by default, set in the client options) is waited out and retried by the SDK. Above the cap the rate-limit error is raised at once, carrying the wait. In code that serves a request, or in a job with a short timeout, lower the cap or catch the rate-limit error and use its wait.

Every error descends from `ProofAge\Sdk\Exceptions\ProofAgeException` (`getCode()` is the HTTP status, `getResponse()` is the
`ProofAge\Sdk\Http\Response`), one class per kind, in `ProofAge\Sdk\Exceptions`: `BadRequestException` (400),
`AuthenticationException` (401), `PaymentRequiredException` (402), `PermissionException` (403), `NotFoundException` (404),
`ConflictException` (409), `ValidationException` (422, with `getErrors()`), `RateLimitException` (429, with
`$retryAfter`: whole seconds or null), `ServerException` (500 to 599), `TransportException` (no HTTP response) and
`WebhookVerificationException`. Any other status (418, 408) is the base `ProofAgeException` itself. `getErrorCode()` is
the API's code. The cause of a `TransportException` is `getPrevious()` for PSR-18 and other transports, and the cURL
errno is in `getCode()` for the bundled one. The class of an error changes the title an error tracker shows, but every
`catch` on `ProofAgeException` still matches. 
The API sends several error bodies and the
exception reads each:

| Body | Sent for | `getMessage()` | `getErrorCode()` | `getErrorData()` |
|---|---|---|---|---|
| `{ error: { code, message } }` | most errors: 401 (also `TIMESTAMP_OUT_OF_RANGE`, `TIMESTAMP_REQUIRED`, `REPLAYED_REQUEST`), 400 `IDEMPOTENCY_KEY_INVALID`, 409 `IDEMPOTENCY_KEY_REUSED` / `IDEMPOTENCY_KEY_IN_PROGRESS`, 403 `TEST_WORKSPACE_ONLY`, 404 `MEDIA_NOT_FOUND`, 422 on submit, 422 `INVALID_STATUS`, 422 `WEBHOOK_SUBSCRIPTION_LIMIT`, 429 `RATE_LIMIT`; on an erasure 403 `VERIFICATION_MISMATCH`, 409 `VERIFICATION_PROCESSING` / `ERASURE_IN_PROGRESS`, 422 `VERIFICATION_NOT_FINAL`, 503 `ERASURE_FAILED` | `error.message` | `error.code` | the `error` object |
| `{ error: { code, message }, errors }` | 422 `VALIDATION_ERROR` on an erasure | `error.message` | `error.code` | the `error` object; `getErrors()` is `errors` |
| `{ code, message, ... }` | 402 `PAYMENT_METHOD_REQUIRED`; upload quality errors: 422 `FACE_NOT_FOUND`, `MAX_ATTEMPTS_REACHED`, ..., 500 `VALIDATION_SERVICE_UNAVAILABLE` | `message` | `code` | the whole body |
| `{ message, errors }` | 422 request validation | `message` | `null` | the whole body; `getErrors()` is `errors` |
| `{ message }` | 403 access denied, 404 `Resource not found` | `message` | `null` | the whole body |

A failure below HTTP — connection refused, DNS, TLS, timeout — throws `TransportException`, which
never carries a response. A media download is never retried after an HTTP status (a 429 raises `RateLimitException` at once) and, by default, not after a transport failure either (`download_retry_attempts` is 1; raising it is an opt-in extension beyond standard v1 that retries only a connection failure before the request left, never a timeout or a failure mid-body). A failure while the download body is being read (a connection reset mid-body) is a `TransportException` with the cause in `getPrevious()`; a local file error from `downloadMediaTo()` (the destination cannot be written or renamed) stays a `\RuntimeException`. A missing or malformed id (empty, `.`, `..`, or containing `/`, `?` or `#`) throws `\InvalidArgumentException` before anything is sent. Every SDK exception implements `ProofAge\Sdk\Exceptions\ExceptionInterface`.

## Outbound webhook (ProofAge → the workspace's webhook URL)

Webhooks go to the workspace's `webhook_url` (see `GET /workspace`) and to every webhook
subscription (`POST /webhook-subscriptions`), never to create's `callback_url`, which is only the
browser redirect. The workspace webhook is signed with the workspace's **active** secret key; API
requests are accepted with any secret key that has not been deleted, so verify webhooks with the
active one. A subscription's deliveries are signed with the secret key that signed its create
request while that key exists, and with the active one after it is deleted. A subscription
delivery has the same headers and body, except that without `include_document_data` it leaves out
`document`, `fingerprint_signals` and `manual_moderation.performed_by`, and only its `statuses` are
sent. The workspace webhook leaves out the same three when the workspace's
`webhook_include_document_data` is false, and then gets no `data.updated`. A delivery answered with `410 Gone` deletes the subscription.

Headers: `X-Auth-Client` (api key), `X-Timestamp` (unix seconds), `X-HMAC-Signature`
(= hex HMAC-SHA256 of `{timestamp}.{rawJsonBody}` with the active secret key),
`X-ProofAge-Webhook-Delivery-Id`.

The signature proves the request came from ProofAge and was not altered. The timestamp window (5 minutes by default) means a captured request cannot be sent again after it. Never skip the check.

Inside the window a captured request still verifies. Two things close that gap: apply status changes idempotently (a status you already hold changes nothing), and, if you want the gap closed completely, remember the signatures you accepted for the length of the window and refuse a repeat.

ProofAge retries a delivery your endpoint did not accept, and signs every retry again with a new timestamp, so a retry carries a different signature. The delivery ID stays the same across automatic retries (a manual resend gets a new one): de-duplicate ProofAge's retries on it. It is not covered by the signature, so it is no defence against a replay.

Verify with `ProofAge\Sdk\Webhooks\WebhookVerifier`
(`new WebhookVerifier($apiKey, $secretKey, $tolerance = 300, $maxBodyBytes = 1048576)`;
`verifyHeaders($headers, $rawBody)` throws `WebhookVerificationException` with `errorCode`
`PAYLOAD_TOO_LARGE` (`statusCode` 413, a body over `maxBodyBytes`, checked first and before any
hashing), or `MISSING_SIGNATURE`, `MISSING_TIMESTAMP`, `MISSING_AUTH_CLIENT`, `INVALID_AUTH_CLIENT`,
`TIMESTAMP_TOO_OLD` or `INVALID_SIGNATURE` (`statusCode` 401), and `toArray()` as the response
body; the signature covers the raw bytes only, so a re-serialised body is `INVALID_SIGNATURE`); in Laravel, the `proofage.verify_webhook` middleware of `proofage/laravel-client` wraps
the same sequence.

`$verifier->parse($headers, $rawBody)` verifies and returns a `ProofAge\Sdk\Webhooks\WebhookDelivery` with `verificationId`, `event` (`status.updated` when the payload has none; **this changes from earlier versions, where `event` was absent**), `status`, `reason`, `deliveryId` (the `X-ProofAge-Webhook-Delivery-Id` header, null when absent) and `payload` (the decoded body). `eventCase()`, `statusCase()` and `reasonCase()` return the typed value or null for one this SDK version does not know; `isDecision()` is `event === 'status.updated'`. A signed body that is not a JSON object with string `verification_id` and `status` throws `WebhookVerificationException` with `errorCode` `INVALID_PAYLOAD` (`statusCode` 400). `WebhookDelivery::fromVerified($headers, $rawBody)` does the reading for a caller that verified the request itself. To test your handler, `ProofAge\Sdk\Testing\SignedWebhook::make($payload, $apiKey, $secretKey, $timestamp = null, $deliveryId = null)` builds a signed request: `->body` and `->headers`, signed over the exact bytes of the body.

Body:
```
{
  "verification_id": string,
  "event"?: "status.updated"|"data.updated",   // absent = status.updated (a retry of a delivery created before the field existed); ProofAge\Sdk\Enums\WebhookEvent
  "status": string,                            // on data.updated: the current status, unchanged
  "external_id": string|null,
  "external_metadata": object|null,
  "reason": string|null,                       // only on resubmission_requested, declined, or a review caused by expected details
  "timestamp": string (ISO8601),
  "document": { "type": string|null, "issuing_country": string|null, "issuing_subdivision": string|null, "fields": {...} },   // the array shape of document() without media; absent on a body sent before this existed, on a subscription delivery without include_document_data, and when the workspace's webhook_include_document_data is false
  "changed_fields"?: string[],                 // only on data.updated: names of what the correction changed (document.fields keys, or type, issuing_country, issuing_subdivision), no values
  "reauth"?: { "reference_verification_id": string|null, "reference_verified_at": string|null },   // only on a face re-verification; its document fields are all null
  "expected_details"?: { "result": string|null, "fields": {...} },  // only when the verification was created with expected_details; see above
  "duplicate_detected"?: true,                 // present only when a duplicate was found
  "duplicate_count"?: int,                     // with duplicate_detected: every match found
  "duplicate_of"?: { "verification_id": string, "external_id": string|null },   // the first match
  "fingerprint_signals"?: { "ip_address"?, "ip_country_code"?, "ip_timezone"?, "device_timezone"?, ... },  // present only when signals were collected, and not when webhook_include_document_data is false
  "manual_moderation"?: { "action": "approve"|"decline", "reason": string, "source": string,
                          "performed_by"?: string, "source_status"?: string|null, "source_reason"?: string|null }   // performed_by is absent on a subscription delivery without include_document_data, and when webhook_include_document_data is false
}
```

**Dispatch on `event` first** (`$delivery->eventCase()`).
`status.updated` is every webhook you already know: the verification moved to `status`.
`data.updated` means someone on the tenant's team corrected document fields the reader got wrong
(console or MCP): `status` is the current one and a correction never changes it, `document` holds the
corrected values and `changed_fields` names what changed. It is not a decision: update the stored
document fields and leave the verification's status alone. A handler that ignores `event` sees what
looks like a resend of the same status, which it must tolerate anyway (apply a status
idempotently, as above). `tryFrom()` returns null for an
event added later: ignore it with a 2xx.

`document` is on every decision webhook, whatever the status: the same object `document()` returns
(`type`, `issuing_country`, `issuing_subdivision`, `fields`; see its array shape in `src/Resources/VerificationResource.php`),
without `media` and `meta`. KYC workspaces receive eleven `fields`; age workspaces receive
`first_name`, `last_name`, `date_of_birth` and `document_number` only, the other seven keys being
absent. `null` means not read, not printed, or no document read at all (an age estimate without an
ID, a test workspace, a wallet check). A resend and a manual retry carry the document as it is now,
an automatic retry the body as first sent; after erasure only `type` and `issuing_country` remain.
Read the body through `parse()` (or `payload`), treat `document` as optional (a body sent before it existed lacks it, and so does a subscription delivery without `include_document_data`), and do not log the body.

## Keeping this in sync

This contract is drift-tested against `resources/openapi.json` via `tests/ApiContractTest.php`,
so it stays aligned with the API. Maintainers refreshing it after an API change: run
`composer run sync-spec` (copies the published spec from `https://docs.proofage.net/openapi.json`
into `resources/`, vendors the SDK standard into `tests/sdk-standard/` and regenerates `src/Enums/VerificationReason.php` and `VerificationStatus.php` from the spec's `x-proofage`; `composer run check-drift` compares both with the live ones), then make `tests/ApiContractTest.php` pass by updating
`tests/Support/ApiContractMap.php`, the `@param`/`@return` shapes in `src/Resources/`, and this
file together. The checklist for carrying an API change to every client is
`.ai/guidelines/api-changes.md` in the ProofAge app repo.
