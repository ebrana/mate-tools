<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Http;

final readonly class BodyPruner
{
    private const int MAX_BYTES = 4096;
    private const int NON_JSON_BYTES = 2048;
    private const int MAX_DEPTH = 8;
    private const int MAX_MAP_KEYS = 40;
    private const array LEVELS = [[5, 300], [3, 200], [2, 120], [1, 80]];

    /**
     * @return array{body: mixed, truncated: bool}
     */
    public function prune(string $content, bool $isJson): array
    {
        if (!$isJson) {
            return $this->pruneText($content);
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return $this->pruneText($content);
        }

        $pruned = $decoded;
        foreach (self::LEVELS as [$maxItems, $maxString]) {
            $truncated = false;
            $pruned = $this->pruneValue($decoded, $maxItems, $maxString, 0, $truncated);
            $size = strlen((string) json_encode($pruned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            if ($size <= self::MAX_BYTES) {
                return ['body' => $pruned, 'truncated' => $truncated];
            }
        }

        $encoded = (string) json_encode($pruned, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return ['body' => mb_strcut($encoded, 0, self::MAX_BYTES), 'truncated' => true];
    }

    /**
     * @return array{body: string, truncated: bool}
     */
    private function pruneText(string $content): array
    {
        return [
            'body' => mb_strcut($content, 0, self::NON_JSON_BYTES),
            'truncated' => strlen($content) > self::NON_JSON_BYTES,
        ];
    }

    private function pruneValue(mixed $value, int $maxItems, int $maxString, int $depth, bool &$truncated): mixed
    {
        if (is_string($value)) {
            if (mb_strlen($value) > $maxString) {
                $truncated = true;

                return mb_substr($value, 0, $maxString).'…';
            }

            return $value;
        }

        if (!is_array($value)) {
            return $value;
        }

        if ($depth >= self::MAX_DEPTH) {
            $truncated = true;

            return '…';
        }

        $isList = array_is_list($value);
        $limit = $isList ? $maxItems : self::MAX_MAP_KEYS;
        $result = [];
        $count = 0;
        foreach ($value as $key => $item) {
            if ($count >= $limit) {
                break;
            }
            $result[$key] = $this->pruneValue($item, $maxItems, $maxString, $depth + 1, $truncated);
            ++$count;
        }

        $remaining = count($value) - $count;
        if ($remaining > 0) {
            $truncated = true;
            $marker = sprintf('+%d more', $remaining);
            if ($isList) {
                $result[] = ['…' => $marker];
            } else {
                $result['…'] = $marker;
            }
        }

        return $result;
    }
}
