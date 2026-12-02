<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Console;

final readonly class ValueFormatter
{
    private function __construct()
    {
    }

    public static function truncate(string $text, int $limit, string $suffix = '…'): string
    {
        return mb_strlen($text) > $limit ? mb_substr($text, 0, $limit - mb_strlen($suffix)).$suffix : $text;
    }
}
