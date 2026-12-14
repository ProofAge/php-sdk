<?php

declare(strict_types=1);

/*
 * Compares the bundled spec and the vendored standard manifest with the live ones.
 *
 * - resources/openapi.json against https://docs.proofage.net/openapi.json (PROOFAGE_OPENAPI_SRC: another URL or local file).
 * - tests/sdk-standard/manifest.json against the manifest of the latest released standard: the highest `v<N>` tag
 *   (compared as a number, so v10 is newer than v9) that `git ls-remote --tags` lists, fetched from
 *   raw.githubusercontent.com/ProofAge/sdk-standard/v<N>/manifest.json. Never `main`, which may hold drafts.
 *   PROOFAGE_STANDARD_SRC (a local directory) replaces the tag lookup and the fetch with that directory's manifest.json;
 *   PROOFAGE_STANDARD_REPO replaces the repository URL given to `git ls-remote`;
 *   PROOFAGE_STANDARD_RAW replaces https://raw.githubusercontent.com/ProofAge/sdk-standard (a URL or a directory
 *   holding v<N>/manifest.json), for tests.
 *   While no `v<N>` tag exists there is nothing to compare: that half is skipped with a message and does not fail.
 *
 * Exit codes: 0 both match (or the standard has no tag yet), 1 something differs (names it and the fixing command),
 * 2 a source cannot be read.
 */

$root = dirname(__DIR__);
$differs = [];
$unreadable = false;

function readSource(string $location): ?string
{
    if (preg_match('#^https?://#', $location) !== 1) {
        return is_file($location) ? (file_get_contents($location) ?: null) : null;
    }

    $body = @file_get_contents($location);

    return $body === false ? null : $body;
}

// The spec.
$specSource = getenv('PROOFAGE_OPENAPI_SRC') ?: 'https://docs.proofage.net/openapi.json';
$liveSpec = readSource($specSource);

if ($liveSpec === null) {
    fwrite(STDERR, "Could not read the live spec {$specSource}\n");
    $unreadable = true;
} elseif (hash('sha256', $liveSpec) !== hash_file('sha256', $root.'/resources/openapi.json')) {
    $differs[] = "resources/openapi.json differs from {$specSource}. Run: composer run sync-spec";
}

// The standard.
$localStandard = getenv('PROOFAGE_STANDARD_SRC') ?: null;
$vendored = (string) file_get_contents($root.'/tests/sdk-standard/manifest.json');

if ($localStandard !== null) {
    $liveManifest = readSource(rtrim($localStandard, '/').'/manifest.json');
    $where = rtrim($localStandard, '/').'/manifest.json';
} else {
    $repository = getenv('PROOFAGE_STANDARD_REPO') ?: 'https://github.com/ProofAge/sdk-standard.git';
    $output = [];
    // Never wait for a credentials prompt on a CI runner; keep git's own words for the failure message.
    putenv('GIT_TERMINAL_PROMPT=0');
    exec('git ls-remote --tags '.escapeshellarg($repository).' 2>&1', $output, $status);

    if ($status !== 0) {
        fwrite(STDERR, "Could not list the tags of {$repository}: ".trim(implode(' ', $output))."\n");
        $unreadable = true;
        $liveManifest = null;
        $where = '';
    } else {
        $latest = null;

        foreach ($output as $line) {
            if (preg_match('#\trefs/tags/v(\d+)(\^\{\})?$#', $line, $match) === 1 && ($latest === null || (int) $match[1] > $latest)) {
                $latest = (int) $match[1];
            }
        }

        if ($latest === null) {
            fwrite(STDOUT, "No released standard tag yet (no v<N> tag in {$repository}): the vendored manifest is not compared.\n");
            $liveManifest = null;
            $where = '';
        } else {
            fwrite(STDOUT, "Latest released standard: v{$latest}\n");
            $raw = rtrim(getenv('PROOFAGE_STANDARD_RAW') ?: 'https://raw.githubusercontent.com/ProofAge/sdk-standard', '/');
            $where = "{$raw}/v{$latest}/manifest.json";
            $liveManifest = readSource($where);
        }
    }
}

if ($where !== '') {
    if ($liveManifest === null) {
        fwrite(STDERR, "Could not read {$where}\n");
        $unreadable = true;
    } elseif ($liveManifest !== $vendored) {
        $differs[] = "tests/sdk-standard/manifest.json differs from {$where}. Run: composer run sync-standard (and raise STANDARD_TAG in scripts/sync-standard.php for a newer version)";
    }
}

foreach ($differs as $message) {
    fwrite(STDERR, "DRIFT: {$message}\n");
}

if ($differs !== []) {
    exit(1);
}

if ($unreadable) {
    exit(2);
}

fwrite(STDOUT, "No drift.\n");
