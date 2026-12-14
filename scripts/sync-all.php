<?php

declare(strict_types=1);

/*
 * `composer run sync-spec`: the bundled spec, the vendored standard and the enums generated from the spec.
 *
 * Nothing is written until both sources have been read and verified (sync-spec.php --verify,
 * sync-standard.php --verify), so a failing fetch cannot leave a new spec with stale enums or a
 * half-vendored standard. Then the three steps write, in order. Any failing step stops the run with its exit code.
 */

$steps = [
    ['sync-spec.php', '--verify'],
    ['sync-standard.php', '--verify'],
    ['sync-spec.php'],
    ['sync-standard.php'],
    ['generate-facts.php'],
];

foreach ($steps as $step) {
    $command = escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/'.$step[0]).(isset($step[1]) ? ' '.$step[1] : '');
    passthru($command, $status);

    if ($status !== 0) {
        fwrite(STDERR, 'sync-all: '.implode(' ', $step)." failed with exit code {$status}\n");
        exit($status);
    }
}
