<?php

declare(strict_types=1);

/*
 * Copies the published OpenAPI spec into this package's bundled resources.
 * Source defaults to https://docs.proofage.net/openapi.json. PROOFAGE_OPENAPI_SRC overrides
 * it with another URL or a local file, for example the docs repo's openapi.json before it
 * is published (the docs repo regenerates it from the app with scripts/sync_openapi.py).
 * With --verify nothing is written: the source is read and checked only (scripts/sync-all.php runs that first).
 */

$src = getenv('PROOFAGE_OPENAPI_SRC') ?: 'https://docs.proofage.net/openapi.json';
$dest = __DIR__.'/../resources/openapi.json';

$isUrl = (bool) preg_match('#^https?://#', $src);

if (! $isUrl && ! is_file($src)) {
    fwrite(STDERR, "Source spec not found: {$src}\n");
    exit(1);
}

$body = @file_get_contents($src);

if ($body === false) {
    fwrite(STDERR, "Could not read {$src}\n");
    exit(1);
}

try {
    $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    fwrite(STDERR, "{$src} is not JSON: {$e->getMessage()}\n");
    exit(1);
}

// The enums are generated from x-proofage: a spec without it would leave them stale.
if (! is_array($decoded) || ! is_array($decoded['x-proofage']['reasons'] ?? null) || ! is_array($decoded['x-proofage']['statuses'] ?? null)) {
    fwrite(STDERR, "{$src} has no x-proofage.reasons and x-proofage.statuses\n");
    exit(1);
}

if (in_array('--verify', $argv, true)) {
    fwrite(STDOUT, "Verified spec: {$src}\n");
    exit(0);
}

if (! is_dir(dirname($dest)) && ! mkdir($concurrent = dirname($dest), 0755, true) && ! is_dir($concurrent)) {
    fwrite(STDERR, "Could not create directory: {$concurrent}\n");
    exit(1);
}

if (file_put_contents($dest, $body) === false) {
    fwrite(STDERR, "Write failed: {$dest}\n");
    exit(1);
}

fwrite(STDOUT, "Synced spec: {$src} -> {$dest}\n");
