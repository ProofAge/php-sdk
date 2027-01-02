# Changelog

## 0.22.0 - 2027-01-02

Implements ProofAge SDK standard v3.

### Security

- **Breaking:** a webhook signature is now checked against the raw request body only. A body that was parsed and
  re-serialised before verification (by a proxy, or because your framework hands you parsed JSON) is refused as
  `INVALID_SIGNATURE`: pass the raw request body. Direct deliveries are unaffected, because ProofAge signs the
  exact bytes it sends. Before, a signature over the body's compact JSON re-encoding was accepted too, so a body
  with different whitespace or an added duplicate key verified although ProofAge never signed those bytes. The
  `status` your handler sees could not be changed this way.

### Removed

- `WebhookSignatureVerifier::CANONICAL_FALLBACK_MAX_BYTES` and the protected method
  `WebhookSignatureVerifier::canonicalizeJsonPayload()`.

## 0.21.0 - 2026-12-30

### Added

- `privacy_mode`, `private_discard_media` and `private_skip_device_signals` in the `workspace()->get()` array shape and
  in every verification shape: the workspace's privacy settings, and the ones a verification was created with. The two
  options are `null` in Protected mode.
- `private_data_deleted_at` in every verification shape: when Private mode finished deleting the photos, video and
  document data. It is `null` until then, and always `null` in Protected mode and when `private_discard_media` is
  `false`.

## 0.20.0 - 2026-12-29

Implements ProofAge SDK standard v2.

### Added

- `expected_details` in the `create()` request shape (the name and date of birth you expect, Identity (KYC)
  workspaces) and in the `find()`, `get()` and `setTestOutcome()` response shapes (how each value compares with the
  document). Webhooks carry the same array in `$delivery->payload`.
- The reason codes `expected_details.name.mismatch`, `expected_details.date_of_birth.mismatch` and
  `expected_details.not_compared`, and `VerificationReason::OUTCOME_REVIEW`.

### Changed

- `VerificationReason::outcome()` can return `review`, and `scope()` `expected_details`. Code that treats every
  outcome other than `declined` as a request to try again must handle `review`.
- A live verification created with expected details can stay in `review`, with a `reason`.

## 0.19.0 - 2026-12-14

Implements ProofAge SDK standard v1.

### Changed

- A 429 with `Retry-After` is waited out, exactly, up to the new `retry_after_cap` setting (60 seconds by default; it was
  a constant 1 second). Code that serves a request can hold a PHP-FPM process for up to two minutes with the defaults
  ((attempts - 1) × cap: two waits of up to 60 seconds): lower the cap or catch `RateLimitException` and use
  `retryAfter`. A cap of `0` stops the `Retry-After` waits only; a 429 without a readable `Retry-After` is still retried
  after `retry_delay`, so set `retry_attempts` to 1 to fail fast on every 429. A 429 without a readable `Retry-After` is
  now retried with the backoff on every method (a `POST` was not). `429 REAUTH_RATE_LIMITED` is thrown at once with
  `retryAfter` null.
- `DELETE webhook-subscriptions/{id}` is no longer retried after a 5xx or a timeout: only `GET` and `HEAD` are
  idempotent by method. The same goes for any `PUT`, `OPTIONS` or `TRACE` sent through `makeRequest()`, which used to be
  retried like a `GET` and now follow the `POST` and `DELETE` rules.
- A `409 IDEMPOTENCY_KEY_IN_PROGRESS` waits exactly its `Retry-After` up to the cap (it was up to 10 seconds, never
  less than `retry_delay`; there is no floor now). Above the cap it throws `ConflictException` at once.
- A `GET` is retried after a 408.
- An id containing `/`, `?` or `#`, or an empty one, `.` or `..`, throws `\InvalidArgumentException` before anything is
  sent.
- A webhook payload without `event` reads as `status.updated` (`WebhookDelivery::$event`).

### Added

- Seven exception classes: `BadRequestException` (400), `PaymentRequiredException` (402), `PermissionException` (403),
  `NotFoundException` (404), `ConflictException` (409), `RateLimitException` (429, with `$retryAfter`) and
  `ServerException` (5xx). `get_class()` and error-tracker titles change for those statuses; every `catch` on
  `ProofAgeException` still matches.
- `VerificationReason` (with `outcome()` and `scope()`) and the status helpers `isFinal()`, `isApproved()`,
  `needsResubmission()`, `filterable()` and `subscribable()`, generated from `x-proofage` of the bundled spec.
- `WebhookVerifier::parse()` and `WebhookDelivery` (event, status, reason, delivery id, typed accessors);
  `SignedWebhook` to test a handler.
- `verifications()->iterate()`.
- The `retry_after_cap` setting; the `$clock` fifth argument of `Client` and the `$clock` argument of the webhook
  verifiers; `Client::STANDARD_VERSION`.
- `composer run check-drift` and a weekly drift job; `composer run generate`.

### Deprecated

- `WebhookReason`: use `VerificationReason::tryFrom($reason)?->scope() === 'aml'`.

## 0.18.0 - 2026-12-11

### Added

- `verifications($id)->setTestOutcome()` takes an optional `document` array: the document values a test outcome
  carries instead of made-up ones (test workspaces only; not with `review`). The bundled spec is updated.

## 0.17.0 - 2026-12-07

### Security

- `WebhookVerifier` refuses a body over 1 MiB as `PAYLOAD_TOO_LARGE` (413) before any other check or hashing. The limit
  is the new fourth constructor argument, `maxBodyBytes`.
- The fallback that re-encodes the body's JSON when the raw body does not verify now runs only for bodies up to
  128 KiB (`WebhookSignatureVerifier::CANONICAL_FALLBACK_MAX_BYTES`). It decoded unauthenticated input of any size,
  so anyone holding the API key could make every request cost a full JSON decode.

## 0.16.0 - 2026-12-06

Runtime fixes from an audit on Alpine, 32-bit, serverless and Windows PHP, each now proved on its real
environment by `runtimes/run.sh` in CI.

### Fixed

- A PHP without `ext-ctype` (Alpine's `php84` without `php84-ctype`) threw `Error: Call to undefined function
  ctype_digit()` from `RetryMiddleware` after the request had been sent. The SDK no longer uses any extension that
  `composer.json` does not require; a test fails if a call to one appears.
- 32-bit PHP: `hrtime(true)` is a float there, and measuring the request duration threw a `TypeError` after the
  request had been sent.
- A PHP with `curl_exec` in `disable_functions`, or without ext-curl, no longer fails on the first request with a bare
  `Error`: `new Client()` throws a `ProofAgeException` that names `Psr18HttpClient`.
- TLS configuration failures (cURL errors 51, 58, 59, 60, 77 and 83, such as PHP on Windows without a CA bundle) are
  `TransportException`s that are not retryable and report `requestMayHaveBeenSent() === false`. Before, error 60 and 77 were
  retried, three times, with the delay in between.

### Added

- `ca_bundle` config key (and `new CurlHttpClient($caBundle)`): a CA file or directory for the bundled transport.
  Without it, PHP on Windows with an empty `curl.cainfo` and `openssl.cafile` now asks libcurl for the Windows certificate
  store (`CURLSSLOPT_NATIVE_CA`).
- A middleware pushed with a name that is already registered replaces that entry in place instead of adding another.
  `onRequest()`, `onResponse()` and `onError()` take an optional name with the same rule. A queue worker or Octane process
  that registers on every job no longer stacks copies.
- README: where to register middleware and listeners, settings for serverless hosts (a default call can take about 92
  seconds, API Gateway allows 29), CA certificates.
- `runtimes/`: a smoke script that runs the golden vectors, webhook verification and signed GET, POST, multipart and
  download calls against a stand-in API that re-checks every signature with its own code, on `php:8.1` and `php:8.5`
  (Alpine), Alpine's own `php84` with no ctype, 32-bit (`linux/386`), `bref/php-84` on a read-only file system, a PHP
  without `curl_exec`, and Windows.

### Changed

- `phpunit.xml` fails on deprecations; the test echo server no longer needs ext-pcntl.

## 0.15.0 - 2026-11-21

### Added

- Every request now carries `X-Timestamp` (Unix seconds) and is signed over `{timestamp}.{canonical}`.
  The timestamp is read, and the signature computed, on every attempt, so a retry is signed afresh: the
  API accepts a timestamped request other than `GET`/`HEAD` once and refuses a repeated signature with
  `401 REPLAYED_REQUEST`. `Signer::sign()`, `signRaw()`, `signMultipart()`, `canonicalRaw()` and
  `canonicalMultipart()` take an optional trailing `$timestamp`; without it they sign the legacy string
  as before. `SignMiddleware` takes an optional clock for tests.
- `verifications()->create()` and `webhookSubscriptions()->create()` send an `Idempotency-Key`: a fresh UUID
  v4 per call, reused by the SDK's own retries, or your own as the new optional second argument
  (`idempotencyKey`, 1 to 255 printable ASCII characters).
- Retries: a `POST` that carries an `Idempotency-Key` is retried like a `GET` (transport failure, 429, 5xx),
  and a `409 IDEMPOTENCY_KEY_IN_PROGRESS` is retried after its `Retry-After` (at most 10 seconds). A call
  without a key retries as before, and `429 REAUTH_RATE_LIMITED` is still not retried.
- A non-`GET` request answered `401 REPLAYED_REQUEST` (an identical request was signed in the same second;
  nothing was processed) is resent once after the clock reaches the next whole second, with a new
  `X-Timestamp` and signature and the same `Idempotency-Key`, whatever the retry policy says. It does not count
  against `retry_attempts`; a second `REPLAYED_REQUEST` is thrown. `RetryMiddleware` takes an optional clock.
- Clock skew: a `401 TIMESTAMP_OUT_OF_RANGE` with a parseable `Date` header makes the client adopt the
  server's time (an offset shared by all its later requests), sign again and resend once, any method, with
  the same `Idempotency-Key` and outside `retry_attempts`. Without a `Date` header, or on a second refusal, it
  throws as before.
- Before any re-attempt of a non-`GET`/`HEAD` request (retry, replay resend or skew resend) the SDK waits until
  the clock is past the previous attempt's timestamp second; one sleep, the longer of that and `retry_delay`.
- The retry policy decides on a flag `Client` sets on the two creates (`Request::$idempotencyKeyed`), not on the
  presence of an `Idempotency-Key` header, so a header added by a middleware to `submit()` or `uploadMedia()`
  does not make them retryable on a 5xx. New `ProofAge\Sdk\Http\Clock`; `SignMiddleware` and
  `RetryMiddleware` accept it (or a callable) as their clock.
- Error codes `TIMESTAMP_OUT_OF_RANGE`, `TIMESTAMP_REQUIRED`, `REPLAYED_REQUEST`, `IDEMPOTENCY_KEY_INVALID`,
  `IDEMPOTENCY_KEY_REUSED` and `IDEMPOTENCY_KEY_IN_PROGRESS` are documented in `AGENTS.md`; they arrive
  through `getErrorCode()` like every other code.
- `resources/hmac-vectors.json` has a `timestamped` set, executed by `tests/Signing/HmacVectorsTest.php`.
- `resources/openapi.json` synced from the docs (`requestTimestamp` security scheme, `Idempotency-Key`).

### Changed

- A custom `HttpClient` or middleware that copied the signature of a request and re-sent it later must now
  also send its `X-Timestamp`; the SDK itself needs no change. `create()` of both resources has a new
  optional parameter, so a subclass that overrides it must accept it.

## 0.14.0 - 2026-11-19

### Changed

- `base_url` is optional and defaults to `https://api.proofage.net`. Passing `null` also means the
  default; an explicit empty string is still a configuration error.
- A trailing `/{version}` on `base_url` is ignored. `https://api.proofage.net/v1`, the address the API
  reference prints, used to make every call go to `/v1/v1/...` and fail with 404. A path prefix in
  front of the version (a proxy) is kept.

## 0.13.0 - 2026-11-18

### Added

- `webhook_include_document_data` in the `workspace()->get()` array shape. When it is `false`,
  webhooks to `webhook_url` carry no `document`, `fingerprint_signals` or
  `manual_moderation.performed_by`, and no `data.updated` is sent there.
- `resources/openapi.json` synced from the docs.

## 0.12.0 - 2026-11-14

### Removed

- **Breaking (0.x, a minor release):** `similarity` is no longer in the `reauth` array of a face
  re-verification, in the API responses and in the webhook. The block holds
  `reference_verification_id` and `reference_verified_at` only; trust the decision (`status`, and
  `reason` `reference.face.mismatch` when declined). There is no replacement field, and a test
  re-verification has no illustrative score either. Remove any read of `reauth['similarity']`.
- `resources/openapi.json` synced from the docs.

## 0.11.0 - 2026-11-14

### Added

- Face re-verification: `verifications()->create()` takes `reference_verification_id`, the id of an
  approved, document-based verification of the same workspace. The person takes a selfie only; it is
  compared 1:1 with that verification's face and decided automatically, and it is not billed. The
  response, `find()`, `list()` and the webhook carry a `reauth` array
  (`reference_verification_id`, `reference_verified_at`, `similarity`) on re-verifications only. The
  refusals (`REFERENCE_VERIFICATION_NOT_FOUND`, `REFERENCE_NOT_APPROVED`, `REFERENCE_NOT_SUPPORTED`,
  `REFERENCE_UNAVAILABLE`, `REAUTH_RATE_LIMITED`, and `REAUTH_HOSTED_ONLY` on the headless capture
  calls) are documented in the README and `AGENTS.md`.
- `resources/openapi.json` synced from the docs.

## 0.10.0 - 2026-11-06

### Added

- `verifications($id)->erasePersonalData(['reason_code' => ..., 'reason' => ...])` calls
  `DELETE /v1/verifications/{id}/personal-data`: it irreversibly erases the verification's images,
  recordings, document fields, analysis results and device data, and returns the verification with
  its `erasure` block. Only `approved`, `declined`, `abandoned` and `expired` verifications can be
  erased; a repeat call returns the verification again.
- `ProofAge\Sdk\Enums\ErasureReasonCode` (`data_subject_request`, `customer_request`,
  `retention_policy`, `test_data`, `other`) names the required `reason_code`; `other` needs a
  `reason`.
- `RetryPolicy::interactive()` takes `idempotent`, which overrides what the method says. The
  erasure `DELETE` uses `false`: it is retried as a `POST` is (a 429 with `Retry-After`, a
  connection that never reached the server), never after its 409, its 503 `ERASURE_FAILED`, another
  5xx or a timeout. Other `DELETE` requests are retried as before.
- `resources/openapi.json` synced from the docs.

## 0.9.1 - 2026-11-02

### Changed

- The README, `LICENSE.md` and the `composer.json` author e-mail point at `proofage.net`. No code
  changes.

## 0.9.0 - 2026-10-09

### Changed

- ProofAge moved its hosts to `proofage.net`. The documented `base_url` is now
  `https://api.proofage.net` (README, `AGENTS.md`). `https://api.proofage.xyz` keeps answering
  with the same keys and signatures, so an existing integration needs no change. The SDK has no
  default `base_url`, so there is no other behaviour change.
- `composer run sync-spec` reads `https://docs.proofage.net/openapi.json` by default; the
  `composer.json` docs link points at `https://docs.proofage.net/api-reference/overview`.
- `resources/openapi.json` synced from the docs: its server and examples name `proofage.net`.

## 0.8.0 - 2026-10-09

### Added

- `verifications()->list($query)` calls `GET /v1/verifications`: filter by `status` (a string, a
  list or `VerificationStatus` cases, sent comma-separated), `external_id`, `limit`, and page with
  `cursor` / `next_cursor`. The query is signed as the API normalizes it.
- `verifications($id)->setTestOutcome(['status' => ..., 'reason' => ...])` calls
  `POST /v1/verifications/{id}/test-outcome` (test workspaces only) and returns the verification.
- `webhookSubscriptions()` with `create()`, `list()` and `delete()` for
  `/v1/webhook-subscriptions`: REST hook URLs that receive the decision webhooks in addition to
  the workspace webhook URL.
- `tests/ApiContractTest.php` checks query parameters and the item fields of list responses
  against the spec.
- `resources/openapi.json` synced from the docs.

## 0.7.0 - 2026-10-08

### Added

- `ProofAge\Sdk\Enums\WebhookEvent` (`status.updated`, `data.updated`) names the new `event` field
  of the webhook body. `data.updated` is sent when a tenant corrects document fields the reader got
  wrong: `status` is the current one, unchanged, `document` holds the corrected values and
  `changed_fields` names what changed. A body without `event` means `status.updated`. `AGENTS.md`
  and the README document it; the SDK has no webhook DTO, so there is no other code change.
- `resources/openapi.json` synced from the docs.

## 0.6.0 - 2026-10-02

### Added

- `verifications($id)->document()` documents `document.issuing_subdivision`: the state or province
  of issuance as a bare code (`FL` with `US`), or `null`, filled today for US driving licences and
  ID cards. It is optional in the array shape and also arrives in the webhook `document`.

## 0.5.0 - 2026-10-01

### Added

- `verifications($id)->document()` documents `fields.address` on identity (KYC) workspaces: the
  printed text as read, trimmed, `null` when empty, not parsed, possibly with line breaks. Age
  workspaces omit it, so it is optional in the array shape. `gender` `X` means the document
  states that the sex is unspecified.
- The decision webhook body carries `document`, the same object `document()` returns without media,
  on every status. `AGENTS.md` documents it; the SDK has no webhook DTO, so there is no code change.
  A resend or a manual retry carries the document as it is now, and after erasure only `type` and
  `issuing_country` remain.
- `resources/openapi.json` synced from the docs.

## 0.4.0 - 2026-09-30

### Added

- `verifications($id)->document()` documents the new response keys: `document.type` and
  `document.issuing_country` on every workspace, and on identity (KYC) workspaces six more
  `fields` (`middle_name`, `gender`, `nationality`, `place_of_birth`, `issue_date`,
  `expiry_date`). Age workspaces receive only the four base fields, so the six keys are optional
  in the array shape. `type` and `gender` are open sets; handle values you do not know.
- `resources/openapi.json` synced from the docs.

## 0.3.2 - 2026-09-29

### Deprecated

- The fields only the ProofAge widget sends are no longer part of the public API and are marked
  deprecated: `fingerprint` and `page_url` on `create()`, the browser fields of `acceptConsent()`
  (`device`, `in_app_browser`, `camera_permission`, `camera_policy_allowed`, `in_iframe`,
  `referrer`), and the capture fields and the `liveness_selfie` type of `uploadMedia()`. The API
  still accepts them, so nothing changes for code that sends them; they will leave the array
  shapes in a future minor release. `AGENTS.md` documents only the public contract.

### Changed

- `resources/openapi.json` is synced from the published docs (`https://docs.proofage.xyz/openapi.json`),
  and `composer run sync-spec` reads it from there by default.

## 0.3.1 - 2026-09-28

### Fixed

- `workspace()->getConsent()` is documented as returning `version: int`, the type the API has
  always sent; the `@return` shape and AGENTS.md said `string`, after the API's own documentation
  (corrected in the app on 2026-09-28). The value your code receives is unchanged.

## 0.3.0 - 2026-09-28

### Added

- Every request carries `X-ProofAge-Sdk: php/{version}` and, unless the request already has one,
  `User-Agent: ProofAge-PHP/{version} (PHP {PHP_VERSION})`, on every attempt and every transport.
  Neither is part of the HMAC signature. The API uses the header to tell SDK traffic apart.
- `Client::VERSION` (the version these headers report, pinned to this changelog by a test) and
  `Client::SDK_HEADER`.
- The `sdk_tokens` and `user_agent_prefix` options, for a package that wraps the SDK: their
  `name/version` tokens and `User-Agent` products are prepended to the SDK's own, which a
  middleware cannot remove. An invalid value throws `ProofAgeException` at construction.
- `SignMiddleware` takes an optional third argument, the identity it applies before signing.

### Changed

- A `PSR-18` client's default `User-Agent` (Guzzle's `GuzzleHttp/7`, or one configured on the
  client) is replaced by the SDK's; set your own through a middleware.

## 0.2.0 - 2026-09-27

### Changed

- A `POST` (create, consent, upload, submit, blocked-face) is no longer retried after a 5xx, a
  3xx, a 429 without `Retry-After`, or a transport failure that may have reached the server (a
  timeout, a dropped connection). The server may already have acted on it, and a retry could
  create a second verification or store an upload twice. It is still retried when the connection
  failed before the request was sent, and on a 429 carrying `Retry-After`. `GET` requests and
  downloads keep their retry behaviour.
- `TransportException` takes a fifth constructor argument, `requestMayHaveBeenSent` (default `true`),
  exposed as `requestMayHaveBeenSent()`. `CurlHttpClient` sets it to `false` for DNS, connect and TLS
  handshake failures. A custom transport that never sets it keeps `GET` retries but loses `POST`
  retries after a failed connection.
- `FakeHttpClient::failedConnection()` throws a `TransportException` marked as never sent, so a
  `POST` is retried after it; the new `FakeHttpClient::timeout()` throws one that may have been sent.

### Added

- `RetryPolicy::isIdempotent()`.
- `VerificationStatus::DOCUMENTS_REQUIRED` (`documents_required`), which the API reports while the
  latest attempt waits for document photos. `VerificationStatus::from()` on such a response used to
  throw `\ValueError`; read the field with `tryFrom()` so a status added later maps to `null`.

### Fixed

- `uploadMedia()` and `submit()` are documented as returning `null`: the API answers both with 200
  and an empty body, never `{"message": ...}`. Their native `?array` return type is unchanged; they
  now return `null` explicitly.
- The `@param`/`@return` shapes and `AGENTS.md` match the API: `duplicate_check` and `erasure` on
  `create()`/`find()`/`get()` and `201` on create; `page_url` on `create()`; the optional browser
  fields of `acceptConsent()` (`device`, `in_app_browser`, `camera_permission`,
  `camera_policy_allowed`, `in_iframe`, `referrer`); `liveness_telemetry` on `uploadMedia()`, whose
  `type`, `side` and `document` are now literal unions; `duplicate_count` and
  `fingerprint_signals` in the webhook body. `AGENTS.md` no longer claims a default base URL
  (`base_url` is required) and no longer says webhooks go to `callback_url`: they go to the
  workspace's webhook URL and are signed with its active secret key. The `downloadMedia()` docblock
  no longer mentions the removed `media[].signed_url`.
- `resources/openapi.json` is refreshed from the API: its server is `https://api.proofage.xyz/v1`
  (was `.com`), `uploadMedia` is `multipart/form-data`, and it describes the real responses of
  create (201, 402), consent, upload and submit (200, empty body) and the `erasure` field. The
  contract test now checks the create, consent and getConsent responses too, reads multipart
  request schemas, and asserts that the endpoints the SDK treats as bodiless have no JSON success
  body in the spec.
- `ProofAgeException` reads every error body the API sends, not only `{"error": {...}}`. A flat
  `{"code", "message"}` (402 `PAYMENT_METHOD_REQUIRED`, the upload quality errors such as 422
  `FACE_NOT_FOUND` and 500 `VALIDATION_SERVICE_UNAVAILABLE`) now gives `getErrorCode()` and
  `getMessage()`; a Laravel `{"message", "errors"}` or `{"message"}` body (422 validation, 403,
  404 "Resource not found") gives `getMessage()`. All of these used to read as
  "ProofAge API request failed" with a null code. When the body is not nested under `error`,
  `getErrorData()` is the whole body instead of `[]`.
- Media downloads send `Accept: application/json, */*;q=0.8` instead of `*/*`
  (`Client::DOWNLOAD_ACCEPT`). The server renders a 403 or a route-level 404 as JSON only when
  JSON is the first acceptable type, so those errors used to arrive as an HTML page with no code or
  message. A successful download still returns the file's bytes.
- `MultipartBody` normalizes its fields once, in the constructor: a null is dropped, `true`/`false`
  become `"1"`/`"0"`, numbers and `\Stringable`s become strings, and an array left empty is
  dropped. The signer and every transport read the same `$fields`, so a transport that casts each
  value to a string (Guzzle's multipart, Illuminate's `attach()`) no longer sends a null or `false`
  as `""` while the signature omitted the one and signed `"0"` for the other — which the server
  answered with 401 `INVALID_SIGNATURE`. A value that is not a scalar, null, `\Stringable` or an
  array of those now throws `\InvalidArgumentException` when the body is built rather than when it
  is encoded.

## 0.1.3 - 2026-09-03

### Fixed

- The API key and the webhook payload no longer reach an exception's stack trace.
  `WebhookVerifier::verify()` and `verifyHeaders()` took the caller's `X-Auth-Client`
  value and the raw body as ordinary arguments, so PHP recorded them in the trace
  frame and `print_r($e)` in a log printed both; `WebhookSignatureVerifier::verify()`
  and `generateSignature()` did the same with the payload. Those parameters are now
  marked `#[\SensitiveParameter]`.
  Note that the attribute takes effect from PHP 8.2. On 8.1, which this package still
  supports, it is ignored and `zend.exception_ignore_args=1` remains the only
  protection — see the README.

## 0.1.2 - 2026-09-03

Fixes from an adversarial review of 0.1.1. Each was reproduced by running code before it was fixed.

### Fixed

- The secret key and request bodies no longer reach `print_r()` / `var_dump()`: `Client`, `Signer`,
  `SignMiddleware`, `Request`, `FilePart`, `RawBody` and both webhook verifiers implement
  `__debugInfo()` (secret redacted, API key and signature masked as the events mask them, bodies as
  size plus sha256), the pipeline's `$next` closures are no longer bound to an object holding the
  signer, and `#[\SensitiveParameter]` keeps the config out of a constructor failure's trace on
  PHP 8.2+. `var_export()`, reflection and Symfony's VarDumper are not covered; the README says so.
- `Response::json()` takes `(?string $key = null, mixed $default = null)` with a dot path, as
  Illuminate's does; `json('error.code')` used to return the whole document because PHP ignores
  extra arguments.
- `downloadMediaTo()` (and `makeStreamedRequest()` with a sink) writes to a temporary sibling file
  and renames it into place after a 2xx; a 404 or a transport failure leaves nothing at the
  destination and a previous file there untouched. The exception still carries the error body.
- `FakeHttpClient` gives every hit its own body stream; a second `downloadMedia()` against one fake
  route used to return an empty string.
- `WebhookVerifier` compares `X-Auth-Client` with `hash_equals()`.
- `RetryMiddleware` does not retry a transport failure the transport marks as not retryable:
  `CurlHttpClient` marks `CURLE_URL_MALFORMAT` and `CURLE_UNSUPPORTED_PROTOCOL`, which are raised by
  the URL alone. `TransportException::isRetryable()` exposes the flag (fourth constructor argument,
  default `true`).
- `README.md` describes the interactive retry policy as implemented (any non-2xx that is not a
  4xx, plus 429 and transport failures), and the golden-vector statements say the server's test
  suite *can* execute the fixture rather than that it does.

### Changed

- `Response::headers()` keeps header names as the server sent them (`Content-Type`, not
  `content-type`); two spellings of one name merge under the first seen. `header()` stays
  case-insensitive. Code that indexed `headers()` with a lower-cased literal must use `header()` or
  the server's spelling. `ResponseEvent::headers()` follows.
- `Client::makeRequest()` / `makeStreamedRequest()` percent-encode each endpoint path segment once,
  so the signed path is the sent path, and throw `\InvalidArgumentException` for an endpoint with
  `.` or `..` segments, a `#`, whitespace or control characters. Those endpoints used to produce a
  401 "HMAC signature is invalid". Pass raw segments; a pre-encoded segment is encoded again.
- `Request::$sink` seen by middleware, events and `FakeHttpClient::sent()` during a download to a
  path is the temporary `{path}.{random}.part` the transport writes to, not the final path.
- `timeout`, `retry_attempts`, `retry_delay` and `download_retry_attempts` must be integers
  (integer-valued strings are accepted); a float such as `timeout => 0.5`, which used to become
  `0` and mean "no timeout" to cURL, now throws `ProofAgeException` at construction. Zero attempts
  still clamp to one.
- `Request::withHeader()` (and the constructor) throw `\InvalidArgumentException` for a header
  value containing CR, LF or NUL, or a name that is not an HTTP token.
- `MultipartBody` (so `uploadMedia()` and `makeRequest()` with files) throws
  `\InvalidArgumentException` for a top-level field name that is not a valid PHP variable name, or a
  file field name used twice; PHP would register those under a different name on the server and
  the signature would not match.

### Added

- `Client::__construct(array $config, ?HttpClient $transport = null, ?ExceptionFactory $exceptions = null, ?callable $sleep = null)`:
  `$sleep` receives microseconds and replaces the `usleep()` between retry attempts, so a host
  framework's time fake covers it (Laravel: `Sleep::usleep(...)`).

## 0.1.0 - 2026-09-02

First release: the ProofAge client extracted from `proofage/laravel-client` 0.6.0 into a
framework-neutral package. Runtime dependencies are `php ^8.1`, `ext-curl`, `ext-json` and
`psr/http-message`.

### Added

- `ProofAge\Sdk\Client` with the resource surface of the Laravel client unchanged:
  `workspace()->get()`, `getConsent()`, `verifications($id)->create()`, `find()`, `get()`,
  `acceptConsent()`, `uploadMedia()`, `submit()`, `document()`, `downloadMedia()`,
  `downloadMediaTo()`, `estimation()`, `blockFace()`; same config keys and defaults, same
  validation messages, same `\InvalidArgumentException('Verification ID is required')` guards.
- `ProofAge\Sdk\Signing\Signer`: the single implementation of both HMAC canonical forms, pinned by
  the golden vectors in `resources/hmac-vectors.json` (shipped in the dist for the server's tests).
- `ProofAge\Sdk\Http\HttpClient` transport interface with three implementations: the default
  `Curl\CurlHttpClient`, `Psr18\Psr18HttpClient` for an existing PSR-18 client, and
  `Testing\FakeHttpClient` for tests without network.
- Middleware pipeline (`pushMiddleware()` / `removeMiddleware()`): Retry outermost, user middleware
  in push order, Sign innermost. Middleware mutates the request before signing and never sees the
  auth headers.
- Events `onRequest()`, `onResponse()`, `onError()` with redacted views (API key and signature
  masked, bodies reduced to sizes and hashes, no response body) and an explicit `raw()`.
- `ProofAge\Sdk\Http\RetryPolicy` carrying both existing policies: interactive (transport failure,
  429, or 5xx; constant delay) and download (transport failure only).
- `ProofAge\Sdk\Exceptions\TransportException` for failures below HTTP, replacing the
  `Illuminate\Http\Client\ConnectionException` that used to escape; `ExceptionInterface` marker;
  `ExceptionFactory` seam so a host framework can have its own subclasses thrown.
- `ProofAge\Sdk\Webhooks\WebhookVerifier`: the framework-free header check sequence
  (`MISSING_SIGNATURE`, `MISSING_TIMESTAMP`, `MISSING_AUTH_CLIENT`, `INVALID_AUTH_CLIENT`,
  `TIMESTAMP_TOO_OLD`, `INVALID_SIGNATURE`) over the moved `WebhookSignatureVerifier`;
  `WebhookVerificationException::toArray()`.
- `ProofAge\Sdk\Stream\ResourceStream`, a PSR-7 stream over `php://temp` or a file, compatible with
  `psr/http-message` 1.x and 2.x.
- Enums `VerificationStatus`, `BlockFaceReasonCode`, `WebhookReason` under `ProofAge\Sdk\Enums`.
- `resources/openapi.json`, `tests/ApiContractTest.php`, `AGENTS.md`, `scripts/sync-spec.php` and
  `scripts/check-release.php`, moved from the Laravel package. The SDK is the source of truth for
  endpoint paths and request shapes.

### Changed from the Laravel client's behaviour

- A query string on an endpoint is now part of the signed path, normalized exactly as the server
  normalizes it (sorted keys, RFC 3986), and the same normalized string is sent in the URL. No
  current endpoint takes query parameters.
- A multipart file path that does not exist throws `\InvalidArgumentException("File not found: …")`
  instead of being silently dropped from the request and the signature.
- A request body `json_encode` cannot produce throws `ProofAgeException('Request body is not
  JSON-encodable')` with the `JsonException` as previous, instead of sending `false`.
- Multipart file contents are read once, at construction of the request, so the hash signed is the
  hash of the bytes sent even if the file changes on disk in between.
- `makeRequest()` and `makeStreamedRequest()` return `ProofAge\Sdk\Http\Response`, which mirrors
  the framework-free surface of Illuminate's response (`status()`, `body()`, `json()`, `header()`,
  `headers()`, `successful()`, `failed()`, `ok()`).
- With the bundled cURL transport a media download is received fully into `php://temp` (spilling
  to disk past 2 MB) before `downloadMedia()` returns; it is never held as a PHP string.
