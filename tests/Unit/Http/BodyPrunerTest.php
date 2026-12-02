<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Http;

use Ebrana\MateTools\Http\BodyPruner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class BodyPrunerTest extends TestCase
{
    #[DataProvider('provideJsonCases')]
    public function testJson(mixed $input, mixed $expectedBody, bool $expectedTruncated): void
    {
        $result = (new BodyPruner())->prune((string) json_encode($input), true);

        self::assertSame($expectedBody, $result['body']);
        self::assertSame($expectedTruncated, $result['truncated']);
    }

    public static function provideJsonCases(): \Generator
    {
        yield 'small body untouched' => [
            'input' => ['a' => 1, 'b' => [1, 2]],
            'expectedBody' => ['a' => 1, 'b' => [1, 2]],
            'expectedTruncated' => false,
        ];

        yield 'five items kept' => [
            'input' => [1, 2, 3, 4, 5],
            'expectedBody' => [1, 2, 3, 4, 5],
            'expectedTruncated' => false,
        ];

        yield 'list above five gets marker' => [
            'input' => [1, 2, 3, 4, 5, 6, 7, 8],
            'expectedBody' => [1, 2, 3, 4, 5, ['…' => '+3 more']],
            'expectedTruncated' => true,
        ];

        yield 'long string truncated' => [
            'input' => ['s' => str_repeat('a', 301)],
            'expectedBody' => ['s' => str_repeat('a', 300).'…'],
            'expectedTruncated' => true,
        ];

        yield 'string of 300 kept' => [
            'input' => ['s' => str_repeat('a', 300)],
            'expectedBody' => ['s' => str_repeat('a', 300)],
            'expectedTruncated' => false,
        ];

        yield 'depth above eight replaced' => [
            'input' => self::nested(10),
            'expectedBody' => self::nestedExpected(),
            'expectedTruncated' => true,
        ];
    }

    public function testMapCappedAtFortyKeys(): void
    {
        $map = [];
        for ($i = 0; $i < 45; ++$i) {
            $map['k'.$i] = $i;
        }

        $result = (new BodyPruner())->prune((string) json_encode($map), true);

        self::assertCount(41, $result['body']);
        self::assertSame('+5 more', $result['body']['…']);
        self::assertTrue($result['truncated']);
    }

    public function testLargeBodyDegradesToStricterLevel(): void
    {
        $rows = [];
        for ($i = 0; $i < 5; ++$i) {
            $rows[] = ['t' => str_repeat('x', 290), 'u' => str_repeat('y', 290), 'v' => str_repeat('z', 290)];
        }

        $result = (new BodyPruner())->prune((string) json_encode($rows), true);

        self::assertIsArray($result['body']);
        self::assertSame(str_repeat('x', 200).'…', $result['body'][0]['t']);
        self::assertTrue($result['truncated']);
    }

    public function testHugeBodyIsHardCut(): void
    {
        $map = [];
        for ($i = 0; $i < 40; ++$i) {
            $map['key'.$i] = [str_repeat('é', 70), 1, 2];
        }

        $result = (new BodyPruner())->prune((string) json_encode($map), true);

        self::assertIsString($result['body']);
        self::assertLessThanOrEqual(4096, strlen($result['body']));
        self::assertTrue($result['truncated']);
    }

    public function testNonJsonCutAtTwoKb(): void
    {
        $result = (new BodyPruner())->prune(str_repeat('a', 3000), false);

        self::assertSame(2048, strlen($result['body']));
        self::assertTrue($result['truncated']);
    }

    #[DataProvider('provideTextCases')]
    public function testTextFallback(string $content, bool $isJson, bool $expectedTruncated): void
    {
        $result = (new BodyPruner())->prune($content, $isJson);

        self::assertSame($content, $result['body']);
        self::assertSame($expectedTruncated, $result['truncated']);
    }

    public static function provideTextCases(): \Generator
    {
        yield 'invalid json falls back to text' => [
            'content' => '{broken',
            'isJson' => true,
            'expectedTruncated' => false,
        ];
        yield 'short html' => ['content' => '<html></html>', 'isJson' => false, 'expectedTruncated' => false];
    }

    /**
     * @return array<string, mixed>
     */
    private static function nested(int $levels): array
    {
        $value = ['leaf' => 1];
        for ($i = 0; $i < $levels; ++$i) {
            $value = ['n' => $value];
        }

        return $value;
    }

    /**
     * @return array<string, mixed>
     */
    private static function nestedExpected(): array
    {
        $value = '…';
        for ($i = 0; $i < 8; ++$i) {
            $value = ['n' => $value];
        }

        return $value;
    }
}
