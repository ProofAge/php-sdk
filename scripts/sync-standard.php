<?php

declare(strict_types=1);

/*
 * Vendors the ProofAge SDK standard (fixtures/, schemas/, shared/ and manifest.json) into
 * tests/sdk-standard/, and copies fixtures/hmac-vectors.json over resources/hmac-vectors.json
 * (the app's HmacVectorsTest reads that path).
 *
 * The source is https://raw.githubusercontent.com/ProofAge/sdk-standard/<STANDARD_TAG>/<path>, or
 * the directory named by PROOFAGE_STANDARD_SRC (a local checkout of sdk-standard).
 *
 * Nothing is written until the manifest is accepted and every listed file has been read and has
 * the sha256 the manifest states. One bad file exits 1, names the path and leaves the tree alone.
 * With --verify that is all it does (scripts/sync-all.php runs it first).
 */

const STANDARD_TAG = 'v1';

$root = dirname(__DIR__);
$dest = $root.'/tests/sdk-standard';
$localSource = getenv('PROOFAGE_STANDARD_SRC') ?: null;

function fail(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(1);
}

function read(string $relativePath): string
{
    global $localSource;

    if ($localSource !== null) {
        $location = rtrim($localSource, '/').'/'.$relativePath;
        $body = is_file($location) ? @file_get_contents($location) : false;
    } else {
        $location = 'https://raw.githubusercontent.com/ProofAge/sdk-standard/'.STANDARD_TAG.'/'.$relativePath;
        $body = @file_get_contents($location);
    }

    if ($body === false) {
        fail("Could not read {$location}");
    }

    return $body;
}

$manifestBytes = read('manifest.json');

try {
    $manifest = json_decode($manifestBytes, true, 512, JSON_THROW_ON_ERROR);
} catch (JsonException $e) {
    fail('manifest.json is not JSON: '.$e->getMessage());
}

if (! is_array($manifest) || ! is_array($manifest['files'] ?? null) || ! is_string($manifest['standard'] ?? null)) {
    fail('manifest.json has no "standard" and "files"');
}

$allowed = '#^(fixtures/[A-Za-z0-9._-]+\.json|schemas/[A-Za-z0-9._-]+\.json|shared/[A-Za-z0-9._-]+\.md)$#';
$files = [];

foreach ($manifest['files'] as $path => $entry) {
    $path = (string) $path;

    if (preg_match($allowed, $path) !== 1 || str_contains($path, '..')) {
        fail("Refused manifest path {$path}: only fixtures/<name>.json, schemas/<name>.json and shared/<name>.md are vendored");
    }

    if (! is_array($entry) || ! is_string($entry['sha256'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $entry['sha256']) !== 1) {
        fail("Manifest entry {$path} has no valid sha256");
    }

    $kinds = $entry['kinds'] ?? [];

    if (! is_array($kinds) || ! array_is_list($kinds) || array_filter($kinds, static fn (mixed $kind): bool => ! is_string($kind) || $kind === '') !== []) {
        fail("Manifest entry {$path}: kinds must be a list of non-empty strings");
    }

    $files[$path] = $entry['sha256'];
}

$contents = [];

foreach ($files as $path => $sha256) {
    $contents[$path] = read($path);

    if (hash('sha256', $contents[$path]) !== $sha256) {
        fail("sha256 mismatch for {$path}: the manifest states {$sha256}, the file hashes to ".hash('sha256', $contents[$path]));
    }
}

if (! isset($contents['fixtures/hmac-vectors.json'])) {
    fail('The manifest does not list fixtures/hmac-vectors.json');
}

if (in_array('--verify', $argv, true)) {
    fwrite(STDOUT, 'Verified standard v'.$manifest['standard'].' ('.count($files)." files)\n");
    exit(0);
}

// Everything is verified: write.
foreach ($contents as $path => $bytes) {
    $target = $dest.'/'.$path;

    if (! is_dir(dirname($target)) && ! mkdir(dirname($target), 0755, true) && ! is_dir(dirname($target))) {
        fail('Could not create '.dirname($target));
    }

    if (file_put_contents($target, $bytes) === false) {
        fail("Write failed: {$target}");
    }
}

// Files the manifest no longer lists.
foreach (['fixtures' => 'json', 'schemas' => 'json', 'shared' => 'md'] as $directory => $extension) {
    foreach (glob($dest.'/'.$directory.'/*.'.$extension) ?: [] as $existing) {
        if (! isset($files[$directory.'/'.basename($existing)])) {
            unlink($existing);
            fwrite(STDOUT, 'Removed '.$directory.'/'.basename($existing)."\n");
        }
    }
}

// The manifest goes last, bytes unchanged, so a half-finished run never looks complete.
if (file_put_contents($dest.'/manifest.json', $manifestBytes) === false) {
    fail('Write failed: '.$dest.'/manifest.json');
}

if (! is_dir($root.'/resources') && ! mkdir($root.'/resources', 0755, true) && ! is_dir($root.'/resources')) {
    fail('Could not create '.$root.'/resources');
}

if (file_put_contents($root.'/resources/hmac-vectors.json', $contents['fixtures/hmac-vectors.json']) === false) {
    fail('Write failed: '.$root.'/resources/hmac-vectors.json');
}

fwrite(STDOUT, 'Vendored standard v'.$manifest['standard'].' ('.count($files).' files) from '.($localSource ?? 'https://raw.githubusercontent.com/ProofAge/sdk-standard/'.STANDARD_TAG)." -> {$dest}\n");
