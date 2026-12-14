<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Http;

/**
 * Refuses an id that cannot be exactly one segment of a request path.
 *
 * Client::makeRequest() takes the endpoint as written and splits it on `/`, so an id with a slash
 * would become two segments and one with `?` or `#` would start a query or a fragment. The
 * resources pass every id through here first; Client::resolve() then percent-encodes what is
 * left and still refuses whitespace and control characters.
 *
 * @internal
 */
final class PathSegment
{
    /**
     * @param  string  $name  what the value is, for the message: `verification id`, `media id`, `subscription id`
     *
     * @throws \InvalidArgumentException when the value is empty, `.` or `..`, or contains `/`, `?` or `#`
     */
    public static function of(string $value, string $name): string
    {
        if ($value === '' || $value === '.' || $value === '..' || strpbrk($value, '/?#') !== false) {
            throw new \InvalidArgumentException("Invalid {$name}: it must be one path segment, not empty, \".\" or \"..\", and without \"/\", \"?\" or \"#\"");
        }

        return $value;
    }
}
