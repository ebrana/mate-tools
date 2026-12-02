<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Log;

final readonly class MessageNormalizer
{
    private const array REPLACEMENTS = [
        '~https?://[^\s"\'<>]+~i' => '<url>',
        '~[\w.+-]+@[\w-]+(?:\.[\w-]+)+~' => '<email>',
        '~\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b~i' => '<uuid>',
        '~"[^"]*"~' => '"<str>"',
        "~'[^']*'~" => "'<str>'",
        '~\b(?=[0-9a-f]*\d)[0-9a-f]{8,}\b~i' => '<hex>',
        '~\b\d+(?:[.,]\d+)*\b~' => '<n>',
    ];

    public function stripTrailingContext(string $message): string
    {
        return rtrim((string) preg_replace('~ [{\[](?:"|\]|\}).*$~s', '', $message));
    }

    public function normalize(string $message, ?string $exceptionClass): string
    {
        $pattern = (string) preg_replace(array_keys(self::REPLACEMENTS), array_values(self::REPLACEMENTS), $message);
        $pattern = trim((string) preg_replace('~\s+~', ' ', $pattern));

        if (null !== $exceptionClass && !str_contains($pattern, $exceptionClass)) {
            return $exceptionClass.': '.$pattern;
        }

        return $pattern;
    }

    /**
     * @param array<array-key, mixed> $context
     */
    public function exceptionClass(array $context): ?string
    {
        $exception = $context['exception'] ?? null;

        if (is_string($exception) && 1 === preg_match('~\[object\] \(([\w\\\\]+)\(~', $exception, $matches)) {
            return $matches[1];
        }

        return null;
    }
}
