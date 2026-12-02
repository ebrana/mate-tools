<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Log;

use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Bridge\Monolog\Model\SearchCriteria;
use Symfony\AI\Mate\Bridge\Monolog\Service\LogReader;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Clock\ClockAwareTrait;

final readonly class LogErrorsTool
{
    use ClockAwareTrait;

    private const array SHORTHAND_UNITS = ['m' => 'minutes', 'h' => 'hours', 'd' => 'days', 'w' => 'weeks'];
    private const array LEVELS = [
        'WARNING' => 300,
        'ERROR' => 400,
        'CRITICAL' => 500,
        'ALERT' => 550,
        'EMERGENCY' => 600,
    ];

    private const int SAMPLE_LENGTH = 300;
    private const int MAX_LIMIT = 50;

    /**
     * @param string|array<string, string> $logDirectory single path or map of context name to path
     */
    public function __construct(
        private LogReader $reader,
        private MessageNormalizer $normalizer,
        private string|array $logDirectory,
    ) {
    }

    /**
     * @param string      $since       Shorthand 30m, 24h, 7d, 2w, or any strtotime string, e.g. "-24 hours", "2026-01-31"
     * @param string|null $until       Upper bound, same syntax as since (30m = 30 minutes ago), default now. Without an
     *                                 explicit offset times are server time (UTC); log lines are compared as absolute instants
     * @param string      $level       Minimum level: WARNING, ERROR, CRITICAL, ALERT, EMERGENCY
     * @param string      $environment Log environment (file prefix), e.g. dev, test, prod
     * @param int         $limit       Number of groups returned (1-50)
     */
    #[MateTool(
        name: 'ebr-log-errors',
        title: 'Log errors',
        description: 'Distilled error overview from var/log: errors grouped by normalised message with count, '
            .'level, channel, first/last seen and one sample. Sorted by count. Prefer this over reading '
            .'var/log or monolog-search for "what errors happen". Read-only, never returns log context.',
    )]
    public function errors(
        string $since = '-24 hours',
        ?string $until = null,
        string $level = 'ERROR',
        string $environment = 'dev',
        int $limit = 15,
    ): string {
        $minimum = self::LEVELS[strtoupper($level)]
            ?? throw new \InvalidArgumentException(sprintf('Unknown level "%s". Use: %s.', $level, implode(', ', array_keys(self::LEVELS))));

        if (1 !== preg_match('~^[\w.-]+$~', $environment)) {
            throw new \InvalidArgumentException('Invalid environment.');
        }

        $timestamp = strtotime($this->expandShorthand($since), $this->now()->getTimestamp());

        if (false === $timestamp) {
            throw new \InvalidArgumentException(sprintf('Cannot parse since "%s".', $since));
        }

        $from = $this->now()->setTimestamp($timestamp);
        $to = null;

        if (null !== $until) {
            $untilTimestamp = strtotime($this->expandShorthand($until), $this->now()->getTimestamp());

            if (false === $untilTimestamp) {
                throw new \InvalidArgumentException(sprintf('Cannot parse until "%s".', $until));
            }

            if ($untilTimestamp < $timestamp) {
                throw new \InvalidArgumentException('Until must not be earlier than since.');
            }

            $to = $this->now()->setTimestamp($untilTimestamp);
        }

        $limit = max(1, min(self::MAX_LIMIT, $limit));
        $files = $this->files($environment, $from);

        $groups = [];
        $total = 0;

        $criteria = new SearchCriteria(from: $from, to: $to, limit: PHP_INT_MAX);

        foreach ($this->reader->readFiles($files, $criteria) as $entry) {
            $entryLevel = strtoupper($entry->getLevel());

            $entryLevelValue = self::LEVELS[$entryLevel] ?? 0;

            if ($entryLevelValue < $minimum) {
                continue;
            }

            ++$total;
            $message = $this->normalizer->stripTrailingContext($entry->getMessage());
            $key = $this->normalizer->normalize($message, $this->normalizer->exceptionClass($entry->getContext()));
            $seen = $entry->getDatetime()->format('Y-m-d H:i:s');

            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'pattern' => mb_substr($key, 0, self::SAMPLE_LENGTH),
                    'sample' => mb_substr($message, 0, self::SAMPLE_LENGTH),
                    'count' => 0,
                    'level' => $entryLevel,
                    'channel' => $entry->getChannel(),
                    'firstSeen' => $seen,
                    'lastSeen' => $seen,
                ];
            }

            ++$groups[$key]['count'];
            $groups[$key]['firstSeen'] = min($groups[$key]['firstSeen'], $seen);
            $groups[$key]['lastSeen'] = max($groups[$key]['lastSeen'], $seen);

            if ($entryLevelValue > (self::LEVELS[$groups[$key]['level']] ?? 0)) {
                $groups[$key]['level'] = $entryLevel;
            }
        }

        $sorted = array_values($groups);
        usort(
            $sorted,
            static fn (array $a, array $b): int => [$b['count'], $b['lastSeen']] <=> [$a['count'], $a['lastSeen']],
        );

        $note = [] === $files
            ? ['note' => sprintf(
                'No log files found for environment %s in %s',
                $environment,
                implode(', ', (array) $this->logDirectory),
            )]
            : [];

        return ResponseEncoder::encodeUntrusted([
            ...$note,
            'groups' => array_slice($sorted, 0, $limit),
            'totalEntries' => $total,
            'groupCount' => count($sorted),
            'truncated' => count($sorted) > $limit,
            'files' => array_map(basename(...), $files),
        ]);
    }

    /**
     * @return list<string>
     */
    private function files(string $environment, \DateTimeImmutable $from): array
    {
        $earliest = $from->modify('-1 day')->format('Y-m-d');
        $files = [];

        foreach ($this->reader->getLogFilesForEnvironment($environment) as $file) {
            $matched = 1 === preg_match(
                '~^'.preg_quote($environment, '~').'(?:-(\d{4}-\d{2}-\d{2}))?\.log$~',
                basename($file),
                $matches,
            );

            if (!$matched) {
                continue;
            }

            $date = $matches[1] ?? '9999-12-31';
            if ($date >= $earliest) {
                $files[] = [$date, $file];
            }
        }

        usort($files, static fn (array $a, array $b): int => $a <=> $b);

        return array_map(static fn (array $entry): string => $entry[1], $files);
    }

    private function expandShorthand(string $since): string
    {
        if (1 !== preg_match('~^(\d+)([mhdw])$~', trim($since), $matches)) {
            return $since;
        }

        return sprintf('-%d %s', (int) $matches[1], self::SHORTHAND_UNITS[$matches[2]]);
    }
}
