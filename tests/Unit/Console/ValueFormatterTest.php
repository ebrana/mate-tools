<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Console;

use Ebrana\MateTools\Console\ValueFormatter;
use PHPUnit\Framework\TestCase;

class ValueFormatterTest extends TestCase
{
    public function testTruncate(): void
    {
        self::assertSame('abc', ValueFormatter::truncate('abc', 3));
        self::assertSame('ab…', ValueFormatter::truncate('abcd', 3));
    }
}
