<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Log;

use Ebrana\MateTools\Log\MessageNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MessageNormalizerTest extends TestCase
{
    #[DataProvider('provideNormalizeCases')]
    public function testNormalize(string $message, string $expected, ?string $exceptionClass = null): void
    {
        self::assertSame($expected, (new MessageNormalizer())->normalize($message, $exceptionClass));
    }

    public static function provideNormalizeCases(): \Generator
    {
        yield 'uuid' => [
            'message' => 'Order 0190a5c2-1b3d-7f00-8a11-0123456789ab missing',
            'expected' => 'Order <uuid> missing',
        ];
        yield 'hex id' => ['message' => 'Token deadbeef12345 invalid', 'expected' => 'Token <hex> invalid'];
        yield 'number' => [
            'message' => 'Failed after 3 tries, took 1.5 s',
            'expected' => 'Failed after <n> tries, took <n> s',
        ];
        yield 'double quoted' => ['message' => 'Unknown key "foo bar"', 'expected' => 'Unknown key "<str>"'];
        yield 'single quoted' => ['message' => "Unknown key 'foo bar'", 'expected' => "Unknown key '<str>'"];
        yield 'email' => ['message' => 'Mail to john.doe@example.com failed', 'expected' => 'Mail to <email> failed'];
        yield 'url with query' => [
            'message' => 'GET https://example.com/a/b?x=1&y=2 failed',
            'expected' => 'GET <url> failed',
        ];
        yield 'whitespace collapsed' => ['message' => "a \n  b", 'expected' => 'a b'];
        yield 'exception prefixed' => [
            'message' => 'Boom 5',
            'expected' => 'App\\FooException: Boom <n>',
            'exceptionClass' => 'App\\FooException',
        ];
        yield 'exception not prefixed twice' => [
            'message' => 'App\\FooException happened',
            'expected' => 'App\\FooException happened',
            'exceptionClass' => 'App\\FooException',
        ];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[DataProvider('provideExceptionClassCases')]
    public function testExceptionClass(array $context, ?string $expected): void
    {
        self::assertSame($expected, (new MessageNormalizer())->exceptionClass($context));
    }

    public static function provideExceptionClassCases(): \Generator
    {
        yield 'parsed' => [
            'context' => ['exception' => '[object] (Foo\\Bar\\BazException(code: 0): msg at /a.php:1)'],
            'expected' => 'Foo\\Bar\\BazException',
        ];
        yield 'no exception key' => ['context' => [], 'expected' => null];
        yield 'not a string' => ['context' => ['exception' => ['x']], 'expected' => null];
        yield 'unparsable string' => ['context' => ['exception' => 'plain text'], 'expected' => null];
    }

    #[DataProvider('provideStripCases')]
    public function testStripTrailingContext(string $message, string $expected): void
    {
        self::assertSame($expected, (new MessageNormalizer())->stripTrailingContext($message));
    }

    public static function provideStripCases(): \Generator
    {
        yield 'json object tail' => ['message' => 'Failed {"a":1} {"b":2}', 'expected' => 'Failed'];
        yield 'empty array tail' => ['message' => 'Failed [] []', 'expected' => 'Failed'];
        yield 'empty object tail' => ['message' => 'Failed {}', 'expected' => 'Failed'];
        yield 'braces in text kept' => ['message' => 'Value {x} is bad', 'expected' => 'Value {x} is bad'];
        yield 'no tail' => ['message' => 'Plain message', 'expected' => 'Plain message'];
    }
}
