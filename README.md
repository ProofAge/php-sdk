# ProofAge PHP SDK

Framework-neutral PHP client for the [ProofAge](https://proofage.net) age and identity verification API:
HMAC request signing, the resource methods, streaming media downloads, and inbound webhook
verification. Runtime dependencies are `php ^8.1`, `ext-curl`, `ext-json` and the
`psr/http-message` interfaces — nothing else, so it installs cleanly next to whatever your
project already uses.

Implements ProofAge SDK standard v2 ([the standard](https://github.com/ProofAge/sdk-standard/tree/v2)): the same
error kinds, retry rules, webhook helpers and conformance fixtures as the other ProofAge server SDKs.

On Laravel, use [`proofage/laravel-client`](https://github.com/ProofAge/laravel-client) instead:
it wraps this SDK with a service provider, a facade, the webhook middleware and the
`proofage:verify-setup` command.

## Install

```bash
composer require proofage/php-sdk
```

## First request

```php
use ProofAge\Sdk\Client;

$client = new Client([
    'api_key' => getenv('PROOFAGE_API_KEY'),
    'secret_key' => getenv('PROOFAGE_SECRET_KEY'),
    'base_url' => 'https://api.proofage.net',
]);

$workspace = $client->workspace()->get();
```

Every request is signed with `X-API-Key`, `X-Timestamp` and `X-HMAC-Signature`; you never touch any of them.
The timestamp is read, and the request signed, again on every retry, so keep the host clock right: the API
refuses a timestamp more than 300 seconds off (`TIMESTAMP_OUT_OF_RANGE`) and a repeated signature
(`REPLAYED_REQUEST`). It also
says which SDK sent it: `X-ProofAge-Sdk: php/0.3.0` and `User-Agent: ProofAge-PHP/0.3.0 (PHP 8.4.1)`
(see [SDK identification](#sdk-identification)).

### Configuration

| Key | Default | |
|---|---|---|
| `api_key` | required | Workspace API key |
| `secret_key` | required | Workspace secret key, used only to sign |
| `base_url` | `https://api.proofage.net` | The API origin. A trailing `/v1` (the address the API reference prints) is ignored, since the client adds the version |
| `version` | `v1` | API version segment |
| `timeout` | `30` | Seconds per attempt; a positive integer (sub-second timeouts are not supported) |
| `retry_attempts` | `3` | Attempts for interactive requests; see [Retries](#retries) |
| `retry_delay` | `1000` | Milliseconds between attempts, constant; an integer, 0 allowed |
| `retry_after_cap` | `60` | Seconds: the longest `Retry-After` the SDK waits out on a 429; a longer one throws `RateLimitException` at once. `0` stops every `Retry-After` wait (see [Retries](#retries)) |
| `download_retry_attempts` | `1` | Attempts for media downloads; opt-in extension beyond standard v1: above 1 it retries only a connection failure before the request left, never an HTTP status, a timeout or a failure mid-body |
| `ca_bundle` | PHP's and the system's | Path of a CA bundle file (or a directory of certificates) for the bundled cURL transport; see [Transports](#transports) |
| `sdk_tokens` | `[]` | For a package wrapping this SDK: `name/version` tokens prepended to `X-ProofAge-Sdk` |
| `user_agent_prefix` | `''` | For a package wrapping this SDK: `Name/version` products prepended to the default `User-Agent` |

### Serverless and other short-lived hosts

With the defaults one call can take about 210 seconds in the worst case (3 attempts of 30 seconds = 90, plus
(attempts - 1) = 2 `Retry-After` waits of up to the 60-second cap = 120; the uncounted resends after a 401 `REPLAYED_REQUEST` or `TIMESTAMP_OUT_OF_RANGE` can add one more request each). AWS API Gateway cuts an HTTP request at 29 seconds, Lambda behind it is billed for every
second, and the same goes for Bref, Laravel Vapor and similar hosts. Keep the whole call inside the platform's
limit:

```php
$client = new Client([
    // ...keys...
    'timeout' => 8,        // seconds per attempt; a verification call answers in well under a second
    'retry_attempts' => 2, // worst case about 8 + 1 + 8 = 17 seconds
    'retry_after_cap' => 2, // a 429 that asks for longer throws RateLimitException at once
]);
```

The two one-off resends described under [Retries](#retries) (a clock correction and a replayed request) come on top
and are rare. A `Client` built outside the request handler (a container singleton, a Lambda's global scope) is
reused across invocations, which is what you want.

### Retries

A `GET` (or `HEAD`) gets another attempt after a transport failure, a 408, a 429, or any non-2xx status that is
not a 4xx (a 3xx or a 5xx).

A `DELETE` is retried as a `POST` is: `webhookSubscriptions()->delete()` is not retried after a 5xx or a timeout
(call it again if unsure: a subscription that is gone answers 404). `erasePersonalData()` follows the same rules and
nothing more.

A `POST` — `acceptConsent()`, `uploadMedia()`, `submit()`, `blockFace()`,
`setTestOutcome()` — and every `DELETE` are retried
only when repeating it cannot make the server act twice: when the connection failed before the
request was sent (DNS, connection refused, TLS handshake), or on a 429.
A 5xx, a 408 or a timeout on a `POST` is thrown at once, because the server may already have created the
verification, stored the upload or submitted it. Catch the exception and decide: `get()` tells you
whether a submit went through.

A 429 is retried on every method. With a readable `Retry-After` (whole seconds) the SDK waits exactly that long;
without one, or with one that is not whole seconds, it backs off by `retry_delay`. A `Retry-After` above
`retry_after_cap` (60 seconds by default) is not waited out: `RateLimitException` is thrown at once and its
`retryAfter` holds the wait. **Code that serves a request can hold a PHP-FPM process for up to two minutes on a 429** (two waits of up to 60 seconds with 3 attempts; in general (attempts - 1) × cap).
A cap of `0` stops the `Retry-After` waits: a 429 that asks for any wait throws `RateLimitException` at once (a `Retry-After: 0` waits 0 seconds and retries). It does not stop the `retry_delay` backoff of a 429 that carries no readable `Retry-After`: that one is still retried. To fail fast on every 429, set `retry_attempts` to 1 (no retries at all) or catch `RateLimitException` and use `retryAfter`. `429 REAUTH_RATE_LIMITED` clears
over 24 hours and is always thrown at once, with `retryAfter` null.

A `POST` that carries an `Idempotency-Key` is the exception, and is retried like a `GET`: that is
`verifications()->create()` and `webhookSubscriptions()->create()`. The SDK generates a UUID v4 key per call
and reuses it on every attempt (with a fresh timestamp and signature), so a timeout or a 5xx can never create
a second verification; a `409 IDEMPOTENCY_KEY_IN_PROGRESS` is retried after its `Retry-After` (up to the cap). Pass your own
key to make your own retry safe too:

```php
$verification = $client->verifications()->create(['external_id' => 'order-42'], idempotencyKey: 'order-42');
```

The key is 1 to 255 printable ASCII characters. The same key and request within 24 hours returns the first
response; the same key with another request throws `409 IDEMPOTENCY_KEY_REUSED`.

A non-`GET` request the API refuses with `401 REPLAYED_REQUEST` (an identical request was signed in the same
second, and the signature covers whole seconds only) was never processed, so the SDK waits for the next
whole second, signs it again with a new `X-Timestamp` and resends it once, keeping the `Idempotency-Key`. This
applies to every `POST` and `DELETE` whatever the retry rules above say, and does not count against
`retry_attempts`. A second `REPLAYED_REQUEST` throws `ProofAgeException`.

If the host clock is more than 300 seconds off, the API answers `401 TIMESTAMP_OUT_OF_RANGE` with a `Date`
header. The SDK then takes the server's time from it for this and every later request of the client, signs
again and resends once (outside `retry_attempts`); without a `Date` header, or if it fails again, the
`ProofAgeException` is thrown. Before any re-attempt of a `POST` or `DELETE` the SDK also waits until the
clock is past the previous attempt's timestamp second, so a retry is never refused as a replay; that wait
replaces the wait of that retry (`retry_delay` or `Retry-After`) when it is longer. Only the two creates the SDK sends an `Idempotency-Key`
with are retried on a 5xx or a timeout: a header your own middleware adds elsewhere does not change that.

The five numeric settings (`timeout`, `retry_attempts`, `retry_delay`, `retry_after_cap`, `download_retry_attempts`) must be integers (integer-valued strings such as `getenv()` returns are
accepted); a float or anything else throws `ProofAgeException` at construction.

## Resources

```php
$verification = $client->verifications()->create([
    'callback_url' => 'https://example.com/verification/done',   // where the browser goes afterwards
    'external_id' => 'user-42',
]);

$verification['url'];                          // the link the person opens
\ProofAge\Sdk\Enums\VerificationStatus::tryFrom($verification['status']);

$v = $client->verifications($verification['id']);

$v->get();
$v->acceptConsent(['consent_version_id' => $consent['id'], 'text_sha256' => $consent['text_sha256']]);
$v->uploadMedia(['type' => 'document', 'side' => 'front', 'document' => 'passport', 'file' => '/tmp/front.jpg']);
$v->uploadMedia(['type' => 'selfie', 'file' => new \SplFileInfo('/tmp/selfie.jpg')]);
$v->submit();
$v->document();
$v->estimation();
$v->blockFace(['reason_code' => \ProofAge\Sdk\Enums\BlockFaceReasonCode::UNDERAGE->value]);

$client->workspace()->get();
$client->workspace()->getConsent();
```

### Listing verifications

```php
use ProofAge\Sdk\Enums\VerificationStatus;

$cursor = null;

do {
    $page = $client->verifications()->list([
        'status' => [VerificationStatus::APPROVED, VerificationStatus::DECLINED],   // or 'approved,declined'
        'external_id' => 'user-42',
        'limit' => 100,
        'cursor' => $cursor,
    ]);

    foreach ($page['data'] as $verification) {
        // the shape get() returns, newest first
    }

    $cursor = $page['next_cursor'];
} while ($cursor !== null);
```

`verifications()->iterate($query)` does the paging for you: a generator over every verification, lazy, with the
same query as `list()`:

```php
foreach ($client->verifications()->iterate(['status' => 'approved', 'limit' => 100]) as $verification) {
    // ...
}
```

A status list is sent comma-separated and null entries are left out. The query is signed as the API
normalizes it (keys sorted, RFC 3986 encoding). Send the same filters with every `cursor`.

### Expected details

On an Identity (KYC) workspace, send the name and date of birth you expect and ProofAge compares
them with the ID document ([guide](https://docs.proofage.net/integration/expected-details)):

```php
$created = $client->verifications()->create([
    'external_id' => 'student-4821',
    'expected_details' => ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'date_of_birth' => '1998-04-03'],
]);

// later, or from the webhook payload
$verification = $client->verifications($created['id'])->get();
$verification['expected_details']['result']; // match, partial, mismatch, not_compared or null
```

By default a mismatch leaves a live verification in `review` with a `reason`, for your team to
decide: act on the webhook.

### Test outcomes

In a test workspace, finish a verification with a chosen outcome to exercise your webhook handler
end to end. A live workspace answers 403 with `getErrorCode()` `TEST_WORKSPACE_ONLY`; a
verification already in a final status answers 422 `INVALID_STATUS`.

```php
$client->verifications($id)->setTestOutcome(['status' => 'approved']);
$client->verifications($id)->setTestOutcome(['status' => 'resubmission_requested', 'reason' => 'Blurry photo']);
```

In a document check the outcome carries made-up document values (none with a plain `review`). Pass `document`
to choose some of them; the rest stay made up:

```php
$client->verifications($id)->setTestOutcome([
    'status' => 'approved',
    'document' => ['first_name' => 'Ada', 'date_of_birth' => '2010-05-01'],
]);
```

The keys are the ones `document()` returns. An age workspace takes fewer of them than a KYC one; the
method's PHPDoc and `AGENTS.md` list them. `document` is refused with `review`, except to rehearse a mismatch of expected details.

### Erasing personal data

```php
use ProofAge\Sdk\Enums\ErasureReasonCode;

$verification = $client->verifications($id)->erasePersonalData([
    'reason_code' => ErasureReasonCode::CUSTOMER_REQUEST->value,   // required
    'reason' => 'one-time public demo session',                     // required with OTHER
]);

$verification['erasure'];   // ['erased_at' => ..., 'scope' => 'personal_data', 'reason' => ..., 'requested_via' => 'customer']
```

Removes the images, recordings, document fields, analysis results and device data of an `approved`,
`declined`, `abandoned` or `expired` verification (any other status answers 422
`VERIFICATION_NOT_FINAL`). The status, dates and the fact of the erasure stay, and no webhook is
sent. A repeat call returns the verification again. A 409 (`VERIFICATION_PROCESSING`,
`ERASURE_IN_PROGRESS`) or a 503 (`ERASURE_FAILED`, nothing erased) is not retried by the SDK: call
again after the `Retry-After`, about 3 seconds.

### Face re-verification

Check that the person in front of the camera is the one who passed an earlier ID verification, with a selfie only:

```php
$reverification = $client->verifications()->create([
    'external_id' => 'student-42',
    'reference_verification_id' => $kycVerificationId,   // an approved document verification of the same workspace
]);

// Send the person to $reverification['url']; the decision arrives by webhook.

$verification = $client->verifications()->find($reverification['id']);
$verification['reauth'];   // ['reference_verification_id' => ..., 'reference_verified_at' => ...]
```

The selfie is compared 1:1 with the reference's face and decided on the spot: `approved`, or `declined`
with `reference.face.mismatch` (`reference.unavailable` if the reference was erased in the meantime).
It is not billed, the person takes it in the hosted page (the headless consent, media and submit calls
answer 409 `REAUTH_HOSTED_ONLY`), and `reauth` is on re-verifications only. A refusal throws:
404 `REFERENCE_VERIFICATION_NOT_FOUND`, 422 `REFERENCE_NOT_APPROVED`, `REFERENCE_NOT_SUPPORTED` or
`REFERENCE_UNAVAILABLE` (a `ValidationException`), 429 `REAUTH_RATE_LIMITED` (more than 10 for one
reference in 24 hours; it does not clear within seconds and is not retried). See the
[Face re-verification guide](https://docs.proofage.net/integration/face-reverification).

### Webhook subscriptions

REST hooks (Zapier and the like) subscribe a URL to the decision webhooks, in addition to the
workspace webhook URL. A workspace can have up to 50 (`WEBHOOK_SUBSCRIPTION_LIMIT` past that).

```php
$subscription = $client->webhookSubscriptions()->create([
    'url' => 'https://hooks.zapier.com/hooks/standard/12345678/abcdef/',
    'statuses' => ['approved', 'declined'],   // omit or null for every decision status
    'include_document_data' => false,         // the default: no document, fingerprint signals or moderator
]);

$client->webhookSubscriptions()->list();      // ['data' => [...]], newest first
$client->webhookSubscriptions()->delete($subscription['id']);
```

Deliveries carry the workspace webhook's headers and body and are signed with the secret key that
created the subscription (the active key once that one is deleted). A delivery answered with
`410 Gone` deletes the subscription.

Methods return the decoded JSON as `array|null`; `uploadMedia()`, `submit()` and `blockFace()`
return `null` and `webhookSubscriptions()->delete()` returns nothing, because the API answers them
with an empty body. Every request and response shape is documented
in [`AGENTS.md`](AGENTS.md) and in the `@param`/`@return` PHPDoc on `src/Resources/`.

`uploadMedia()` accepts a path, any `\SplFileInfo` (Symfony's and Laravel's `UploadedFile`
included) or a `ProofAge\Sdk\Http\Body\FilePart`. A path that does not exist throws
`\InvalidArgumentException` before anything is sent. Form fields are sent as the server will read
them back: a null field is left out and a boolean is sent as `1` / `0`, so the signature matches
whichever transport sends the body.

`makeRequest($method, $endpoint, $data, $files)` takes the endpoint relative to the version
segment, with raw (not pre-encoded) path segments: each segment is percent-encoded once, so the
signed path is exactly the path sent. An endpoint containing `.` or `..` segments, a `#fragment`,
whitespace or control characters — things a transport rewrites before sending — throws
`\InvalidArgumentException` rather than producing a 401 "HMAC signature is invalid".

### Media downloads

```php
$stream = $v->downloadMedia($mediaId);          // Psr\Http\Message\StreamInterface
$path = $v->downloadMediaTo($mediaId, '/var/media/front.jpg');
```

Downloads send `Accept: application/json, */*;q=0.8`: the endpoint answers with the file's bytes
regardless, and the header makes the server render a 403 or a 404 as a JSON error the exception can
read instead of an HTML page.

With the bundled cURL transport the body is received into `php://temp`, which spills to disk past
2 MB, and is never held as a PHP string. Downloads never retry an HTTP status (429 included): they
usually run from a queue whose own backoff owns the wait. `download_retry_attempts` (default 1, no retry) is an
opt-in extension beyond standard v1: raised, it retries only a connection failure before the request left, never a
timeout or a failure mid-body.

`downloadMediaTo()` writes to a temporary file next to the destination and renames it into place
only after a 2xx; a 404 or a timeout leaves nothing at the destination (and a file already there
untouched), and the exception still carries the error body.

## Errors

```php
use ProofAge\Sdk\Exceptions\BadRequestException;        // 400
use ProofAge\Sdk\Exceptions\AuthenticationException;    // 401
use ProofAge\Sdk\Exceptions\PaymentRequiredException;   // 402
use ProofAge\Sdk\Exceptions\PermissionException;        // 403
use ProofAge\Sdk\Exceptions\NotFoundException;          // 404
use ProofAge\Sdk\Exceptions\ConflictException;          // 409
use ProofAge\Sdk\Exceptions\ValidationException;        // 422, getErrors()
use ProofAge\Sdk\Exceptions\RateLimitException;         // 429, $retryAfter
use ProofAge\Sdk\Exceptions\ServerException;            // 500 to 599
use ProofAge\Sdk\Exceptions\TransportException;         // connection refused, DNS, TLS, timeout
use ProofAge\Sdk\Exceptions\ProofAgeException;          // every other non-2xx, and the base class of all of them
use ProofAge\Sdk\Exceptions\ExceptionInterface;         // marker: catch the whole family

try {
    $client->verifications()->create($data);
} catch (ValidationException $e) {
    $errors = $e->getErrors();
} catch (RateLimitException $e) {
    $wait = $e->retryAfter;   // seconds, or null when the API sent none
} catch (TransportException $e) {
    // no response: $e->getResponse() is null, $e->getPrevious() is the cause for PSR-18, $e->getCode() the cURL errno
} catch (ProofAgeException $e) {
    $e->getCode();       // HTTP status
    $e->getErrorCode();  // e.g. MEDIA_NOT_FOUND, PAYMENT_METHOD_REQUIRED, FACE_NOT_FOUND; null when the body has none
    $e->getErrorData();  // the `error` object, or the whole body when it is not nested
    $e->getResponse();   // ProofAge\Sdk\Http\Response
}
```

The API nests most errors as `{"error": {"code", "message"}}` but answers 402 and the upload
quality checks with a flat `{"code", "message"}`, request validation with `{"message", "errors"}`
and 403 with `{"message"}`; the exception reads all of them. A 422 from an upload quality check is
a `ValidationException` whose `getErrors()` is empty and whose `getErrorCode()` says what failed.

Missing verification IDs, an id that cannot be one path segment (empty, `.`, `..`, or containing `/`, `?` or `#`) and missing files throw `\InvalidArgumentException`, before anything is sent.

### Dumping SDK objects

`print_r()` and `var_dump()` of a client, a request, a response or an SDK exception — including
the exception's trace with `zend.exception_ignore_args=0` — never show the secret key, show the
API key masked to its last four characters, and show request bodies and uploaded files as sizes
and sha256 hashes. So `error_log(print_r($e, true))` in a catch block is safe.

That protection comes from `__debugInfo()`, which `var_export()`, `(array)` casts, reflection and
Symfony's VarDumper (Laravel's `dd()` / `dump()`) do not honour or only merge with the real
properties. Do not point those at a `Client`, `Signer`, `Request` or `WebhookVerifier`. On PHP
8.1, where `#[\SensitiveParameter]` does not exist, a failure inside the `Client` constructor
still leaves the config array in the trace unless `zend.exception_ignore_args=1`.

## Webhooks

Status webhooks go to the workspace's webhook URL (set in the console; `workspace()->get()` returns
it as `webhook_url`), not to the `callback_url` given to `create()`, which is only where the
person's browser is sent afterwards. ProofAge signs every delivery with `X-Auth-Client`,
`X-Timestamp` and `X-HMAC-Signature` (HMAC-SHA256 of `{timestamp}.{rawBody}`) using the
workspace's **active** secret key; API requests accept any key that has not been deleted, so give
the verifier the active one. The body is documented in [`AGENTS.md`](AGENTS.md).

```php
use ProofAge\Sdk\Webhooks\WebhookVerifier;
use ProofAge\Sdk\Exceptions\WebhookVerificationException;

$verifier = new WebhookVerifier(getenv('PROOFAGE_API_KEY'), getenv('PROOFAGE_SECRET_KEY'));

try {
    $verifier->verifyHeaders(getallheaders(), file_get_contents('php://input'));
} catch (WebhookVerificationException $e) {
    http_response_code($e->statusCode);
    echo json_encode($e->toArray());   // {"error": {"code": "INVALID_SIGNATURE", "message": "..."}}
    exit;
}
```

Codes, in the order they are checked: `PAYLOAD_TOO_LARGE` (413), then `MISSING_SIGNATURE`,
`MISSING_TIMESTAMP`, `MISSING_AUTH_CLIENT`, `INVALID_AUTH_CLIENT`, `TIMESTAMP_TOO_OLD`,
`INVALID_SIGNATURE` (401). The timestamp tolerance defaults to 300 seconds (third constructor
argument). A body over 1 MiB is refused before any hashing (fourth argument, `maxBodyBytes`). When
the raw body does not verify, the verifier also tries the body's JSON re-encoding (a proxy or
framework that re-serialised the JSON), but only for bodies up to 128 KiB.

Read `event` before `status`. It is `status.updated` for a decision, and `data.updated` when someone
on your team corrected document fields the reader got wrong: `status` is then the current one,
unchanged, `document` has the corrected values and `changed_fields` the names of the fields that
changed. A body without `event` (a retry of an older delivery) is `status.updated`. `parse()` verifies and reads the delivery in one call; `WebhookDelivery` carries `event`, `status`, `reason`, the
`deliveryId` and typed accessors that return null for a value this SDK version does not know. **A body without
`event` now reads as `status.updated`** (`event` was absent before):

```php
$delivery = $verifier->parse(getallheaders(), file_get_contents('php://input'));   // throws WebhookVerificationException

if (! $delivery->isDecision()) {
    // data.updated: refresh the stored document fields; this is not a new decision
    http_response_code(200);
    exit;
}

$delivery->statusCase();   // VerificationStatus, or null for a status this SDK version does not know
$delivery->reasonCase();   // VerificationReason, or null
$delivery->deliveryId;     // de-duplicate ProofAge's automatic retries on it
```

A correctly signed body that is not a ProofAge webhook throws `INVALID_PAYLOAD` (400).

## Middleware

A middleware is `callable(Request $request, callable $next): Response`. It runs once per HTTP
attempt and **before signing**, so whatever it changes is what gets signed — a middleware can add
a header or rewrite the body and the signature stays valid. It never sees `X-API-Key`,
`X-HMAC-Signature`, `X-ProofAge-Sdk` or the default `User-Agent`; those are added below it. The
first middleware pushed is the outermost.

```php
use ProofAge\Sdk\Http\Request;
use ProofAge\Sdk\Http\Response;

$client->pushMiddleware(function (Request $request, callable $next): Response {
    return $next($request->withHeader('X-Request-Id', bin2hex(random_bytes(8))));
}, 'request-id');

// Once per logical call rather than per attempt:
$client->pushMiddleware(function (Request $request, callable $next): Response {
    if ($request->attempt === 1) {
        $quota->consume();
    }

    return $next($request);
});

$client->removeMiddleware('request-id');
```

A middleware that returns a `Response` without calling `$next` short-circuits: nothing is signed,
no event fires, nothing is sent.

### Register once, where the client is built

A middleware or listener stays on the client for as long as the client lives. A queue worker, Laravel
Octane, Swoole or RoadRunner keeps its client across jobs and requests, so one registered **per request or per
job** piles up: the hundredth job runs a hundred copies. Register in a service provider's `boot()`, a
container singleton or your bootstrap code, where the client is created.

Give a middleware or a listener a name and registering it again replaces the earlier one in place instead
of adding another, so a provider that boots twice does no harm:

```php
$client->pushMiddleware($middleware, 'request-id');   // a second call with 'request-id' replaces the first
$client->onRequest($listener, 'audit-log');           // the same for onRequest, onResponse and onError
```

Without a name every call adds an entry. Use names that are yours (`myapp.request-id`): a name another package also uses replaces its entry.

## SDK identification

Every request carries `X-ProofAge-Sdk`: `name/version` tokens separated by single spaces, the
outermost wrapper first and this SDK's `php/{Client::VERSION}` last. On its own the SDK sends
`php/0.3.0`; `proofage/laravel-client` sends `laravel/0.9.0 php/0.3.0` (versions here are
examples). The `User-Agent` is `ProofAge-PHP/0.3.0 (PHP 8.4.1)` unless the request already has
one. Neither header is part of the HMAC signature.

Both are set below the middleware, on every attempt, so a middleware cannot remove or replace
`X-ProofAge-Sdk` (whatever it sets there is overwritten); it can set its own `User-Agent`, which
is then sent as is. A package that wraps the SDK adds itself with two options, validated at
construction:

```php
$client = new Client($config + [
    'sdk_tokens' => ['acme-shop/2.1.0'],              // lowercase name, outermost first
    'user_agent_prefix' => 'AcmeShop/2.1.0',          // User-Agent products, space-separated
]);
// X-ProofAge-Sdk: acme-shop/2.1.0 php/0.3.0
// User-Agent: AcmeShop/2.1.0 ProofAge-PHP/0.3.0 (PHP 8.4.1)
```

A PSR-18 client's own default `User-Agent` (Guzzle's `GuzzleHttp/7`, or one set in its
`headers` option) is replaced, because the SDK puts its `User-Agent` on the request itself; set
yours through a middleware instead.

## Events

Events observe the signed request going down and the response or transport failure coming back,
once per attempt.

```php
use ProofAge\Sdk\Events\{RequestEvent, ResponseEvent, ErrorEvent};

$client->onRequest(fn (RequestEvent $e) => $log->info('proofage.request', [
    'method' => $e->method(),
    'url' => $e->url(),
    'attempt' => $e->attempt(),
    'headers' => $e->headers(),   // ['X-API-Key' => '****7f2a', 'X-HMAC-Signature' => '4c6daa63...', ...]
    'body' => $e->body(),         // ['kind' => 'multipart', 'fields' => [...], 'files' => [['name' => 'file', 'filename' => 'front.jpg', 'bytes' => 183422, 'sha256' => '...']]]
]));

$client->onResponse(fn (ResponseEvent $e) => $metrics->timing('proofage.request_ms', $e->durationMs(), [
    'status' => $e->status(),
    'attempt' => $e->attempt(),
]));

$client->onError(fn (ErrorEvent $e) => $log->warning('proofage.transport', [
    'attempt' => $e->attempt(),
    'error' => $e->exception()->getMessage(),
]));
```

An HTTP error status is a response and arrives through `onResponse`; `onError` fires only for
transport failures. A listener that throws aborts the request.

### What the events redact, and what `raw()` exposes

Events are views built for logging. `RequestEvent::headers()` masks `X-API-Key` to its last four
characters and `X-HMAC-Signature` to its first eight; `RequestEvent::body()` reduces a JSON body
to its byte count and sha256 and each file to name, filename, size and sha256 (scalar form fields
such as `type` and `side` are shown verbatim); `ResponseEvent` has no body accessor at all.

`raw()` on any event returns the underlying `Request` or `Response` with everything in it: the
API key, a signature that replays the request until the API's 300-second timestamp window closes, document photos and selfies in multipart bodies, and response bodies carrying names,
dates of birth and document numbers. Call it deliberately, and do not log what it returns.

## Transports

The default transport is a bundled cURL client (`ProofAge\Sdk\Http\Curl\CurlHttpClient`): one
handle per request, TLS verification on, no redirects, 10 s connect timeout.

It needs ext-curl with `curl_exec()` enabled. A host that lists `curl_exec` in `disable_functions` (some
shared hosting and hardened containers) makes `new Client(...)` throw a `ProofAgeException` that says so;
pass a [PSR-18](#psr-18) transport as the second argument instead.

**CA certificates.** cURL verifies the server's certificate against the CA bundle PHP finds: `curl.cainfo` or
`openssl.cafile` in `php.ini`, else the system's. PHP on Windows ships no bundle; the SDK then asks cURL for the
Windows certificate store (`CURLSSLOPT_NATIVE_CA`, libcurl 7.71 or newer), and where that is unavailable the
request fails with cURL error 60 (`SSL certificate problem: unable to get local issuer certificate`). A minimal
Linux image without `ca-certificates` fails the same way. `ca_bundle` is added to the locations libcurl already searches. Either install a bundle or point the client at one:

```php
$client = new Client(['api_key' => $key, 'secret_key' => $secret, 'ca_bundle' => 'C:\\php\\cacert.pem']);
```

A certificate or CA-bundle failure (cURL errors 51, 58, 59, 60, 77, 83) is thrown at once as a
`TransportException` with `isRetryable()` false and `requestMayHaveBeenSent()` false: every attempt would
fail the same way.

### PSR-18

If you already have a PSR-18 client and PSR-17 factories:

```php
use ProofAge\Sdk\Http\Psr18\Psr18HttpClient;

$factory = new \GuzzleHttp\Psr7\HttpFactory;
$transport = new Psr18HttpClient(new \GuzzleHttp\Client(['timeout' => 30]), $factory, $factory);

$client = new Client($config, $transport);
```

PSR-18 has no per-request timeout, so `timeout` from the config is not applied there; configure
it on your client. Any `Psr\Http\Client\ClientExceptionInterface` surfaces as
`TransportException` with the original as `getPrevious()`.

### Your own

Implement `ProofAge\Sdk\Http\HttpClient` — one method, `send(Request): Response` — and pass it as
the second constructor argument. A transport sends exactly what it is given and never retries or
throws on an HTTP status; the SDK owns both. When it fails below HTTP it throws `TransportException`;
pass `requestMayHaveBeenSent: false` only when it knows the request never left (the connection was
never made), which is what allows a `POST` to be retried.

## Testing your integration

`ProofAge\Sdk\Testing\FakeHttpClient` ships in the package and needs no network:

```php
use ProofAge\Sdk\Testing\FakeHttpClient;

$fake = new FakeHttpClient([
    'api.proofage.net/v1/workspace' => FakeHttpClient::json(['id' => 'ws_1', 'name' => 'Acme']),
    'api.proofage.net/v1/verifications/*' => [               // a sequence
        FakeHttpClient::json(['error' => ['code' => 'RATE_LIMIT']], 429, ['Retry-After' => '1']),
        FakeHttpClient::json(['id' => 'ver_1', 'status' => 'created']),
    ],
    '*' => FakeHttpClient::failedConnection(),
]);

$client = new Client($config, $fake);

$client->workspace()->get();

$fake->assertSent(fn ($request) => $request->method === 'GET' && str_ends_with($request->url, '/v1/workspace'));
$fake->assertSentCount(1);
```

Patterns use `*` wildcards and are tried in order. `FakeHttpClient::failedConnection()` fails
before sending (a `POST` is retried after it); `FakeHttpClient::timeout()` fails after the request may
have arrived (a `POST` is not). `sent()` returns the requests as the transport
received them — signed, one per attempt — so you can assert `X-HMAC-Signature` and
`$request->body->bytes` directly. An unmatched URL throws `\LogicException`.

`ProofAge\Sdk\Testing\SignedWebhook` builds a signed webhook request for your handler tests, signed over the exact
bytes of its body:

```php
use ProofAge\Sdk\Testing\SignedWebhook;

$signed = SignedWebhook::make(['verification_id' => 'ver_1', 'status' => 'approved'], $apiKey, $secretKey);
// $signed->body and $signed->headers (X-HMAC-Signature, X-Timestamp, X-Auth-Client, X-ProofAge-Webhook-Delivery-Id)
```

The wait between retry attempts is `usleep()` unless you pass a fourth constructor argument,
`callable(int $microseconds): void` (a fifth, `callable(): int`, replaces the clock for a fake one); a test that exercises retries passes a recorder or
`static fn () => null` so it does not sleep for real (the Laravel package passes `Sleep::usleep(...)`
so `Sleep::fake()` covers it).

## Contract

`resources/openapi.json` is the bundled API spec and `resources/hmac-vectors.json` the golden
signature vectors this SDK executes in its test suite; the rest of the standard's conformance fixtures are vendored in
`tests/sdk-standard/`. The reason and status enums are generated from the spec's `x-proofage`. The fixture ships in the dist so the ProofAge
server's tests can execute the same file; until they do, the two implementations agree by
inspection. See [`AGENTS.md`](AGENTS.md).

## License

MIT. See [`LICENSE.md`](LICENSE.md).
