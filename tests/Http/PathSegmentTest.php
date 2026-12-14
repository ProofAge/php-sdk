<?php

declare(strict_types=1);

namespace ProofAge\Sdk\Tests\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ProofAge\Sdk\Http\PathSegment;

class PathSegmentTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function accepted(): iterable
    {
        yield 'uuid' => ['0192a3b4-c5d6-7e8f-9a0b-1c2d3e4f5a6b'];
        yield 'word' => ['abc_DEF-123'];
        yield 'dot and tilde inside' => ['v1.2~x'];
        yield 'percent sign' => ['a%2Fb'];
        yield 'non-ASCII' => ['jürgen'];
        yield 'dotted name' => ['...'];
    }

    #[DataProvider('accepted')]
    public function test_an_id_that_can_be_one_segment_is_returned_unchanged(string $value): void
    {
        $this->assertSame($value, PathSegment::of($value, 'verification id'));
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield 'empty' => [''];
        yield 'dot' => ['.'];
        yield 'dot dot' => ['..'];
        yield 'slash' => ['a/b'];
        yield 'leading slash' => ['/a'];
        yield 'question mark' => ['a?b'];
        yield 'hash' => ['a#b'];
    }

    #[DataProvider('refused')]
    public function test_an_id_that_cannot_be_one_segment_is_refused_with_its_name(string $value): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid media id');

        PathSegment::of($value, 'media id');
    }
}
