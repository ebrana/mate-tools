<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Profiler;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\CollectorFormatterInterface;
use Symfony\Component\HttpKernel\DataCollector\DataCollectorInterface;

/**
 * @implements CollectorFormatterInterface<DoctrineDataCollector>
 */
final readonly class CompactDoctrineCollectorFormatter implements CollectorFormatterInterface
{
    private const int MAX_TABLES = 15;
    private const int MAX_REPEATED = 10;
    private const int SQL_LENGTH = 160;

    public function getName(): string
    {
        return 'db';
    }

    /**
     * @return array<string, mixed>
     */
    public function format(DataCollectorInterface $collector): array
    {
        $collector = $this->assertCollector($collector);

        $statements = [];
        $tables = [];
        /** @var iterable<iterable<array{sql?: string, executionMS?: float|int}>> $allQueries */
        $allQueries = $collector->getQueries();
        foreach ($allQueries as $queries) {
            foreach ($queries as $query) {
                $sql = trim((string) preg_replace('/\s+/', ' ', (string) ($query['sql'] ?? '')));
                $table = $this->extractTable($sql);
                $timeMs = (float) ($query['executionMS'] ?? 0.0) * 1000;

                $statements[$sql] ??= ['table' => $table, 'count' => 0];
                ++$statements[$sql]['count'];

                $tables[$table] ??= ['table' => $table, 'queries' => 0, 'time_ms' => 0.0];
                ++$tables[$table]['queries'];
                $tables[$table]['time_ms'] += $timeMs;
            }
        }

        $byTable = array_values($tables);
        usort($byTable, static fn (array $a, array $b): int => $b['queries'] <=> $a['queries']);

        $repeated = [];
        foreach ($statements as $sql => $statement) {
            if ($statement['count'] >= 2) {
                $repeated[] = [
                    'table' => $statement['table'],
                    'count' => $statement['count'],
                    'sql' => mb_substr($sql, 0, self::SQL_LENGTH),
                ];
            }
        }
        usort($repeated, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'query_count' => $collector->getQueryCount(),
            'total_time_ms' => round($collector->getTime() * 1000, 2),
            'distinct_statements' => count($statements),
            'by_table' => array_map(
                static fn (array $row): array => [
                    'table' => $row['table'],
                    'queries' => $row['queries'],
                    'time_ms' => round($row['time_ms'], 2),
                ],
                array_slice($byTable, 0, self::MAX_TABLES),
            ),
            'repeated' => array_slice($repeated, 0, self::MAX_REPEATED),
            'truncated' => count($byTable) > self::MAX_TABLES || count($repeated) > self::MAX_REPEATED,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function getSummary(DataCollectorInterface $collector): array
    {
        $collector = $this->assertCollector($collector);

        return [
            'query_count' => $collector->getQueryCount(),
            'total_time_ms' => round($collector->getTime() * 1000, 2),
        ];
    }

    private function assertCollector(DataCollectorInterface $collector): DoctrineDataCollector
    {
        if (!$collector instanceof DoctrineDataCollector) {
            throw new \InvalidArgumentException(sprintf('Expected %s.', DoctrineDataCollector::class));
        }

        return $collector;
    }

    private function extractTable(string $sql): string
    {
        $pattern = '/\bFROM\s+["`]?([\w.]+)|\bUPDATE\s+["`]?([\w.]+)|\bINSERT\s+INTO\s+["`]?([\w.]+)/i';
        if (1 === preg_match($pattern, $sql, $matches)) {
            foreach ([1, 2, 3] as $index) {
                if (isset($matches[$index]) && '' !== $matches[$index]) {
                    return $matches[$index];
                }
            }
        }

        return '?';
    }
}
