<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Database;

use Doctrine\DBAL\Connection;
use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Encoding\ResponseEncoder;

final readonly class SqlTool
{
    private const int DEFAULT_LIMIT = 50;
    private const int MAX_LIMIT = 200;
    private const int MAX_CELL_LENGTH = 200;
    private const string BLOCKED_PATTERN = '/\b(pg_read_\w+|pg_ls_\w+|pg_stat_file|pg_stat_reset\w*|pg_file_\w+'
        .'|pg_terminate_backend|pg_cancel_backend|pg_reload_conf|pg_rotate_logfile|pg_advisory\w*|pg_sleep\w*'
        .'|dblink\w*|lo_\w+|copy|set_config|pg_promote|query_to_xml\w*|cursor_to_xml\w*)\b/i';

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param string $sql   A single SELECT, WITH or EXPLAIN statement
     * @param int    $limit Maximum number of rows returned (1-200)
     */
    #[MateTool(
        name: 'ebr-sql',
        title: 'SQL',
        description: 'Run one read-only SELECT/WITH/EXPLAIN statement against the local dev database '
            .'(READ ONLY transaction as role pg_read_all_data, 5s timeout, always rolled back). '
            .'Returns columns, rows (cells truncated to 200 chars), rowCount, truncated, durationMs. '
            .'Max 200 rows. Use the table tool for schema. '
            .'EXPLAIN ANALYZE is rejected. Any identifier, literal or comment named like a blocked function '
            .'(e.g. copy, lo_*, pg_sleep*) is rejected too, as are U& unicode escapes. '
            .'A ";" anywhere (also inside a string literal) is rejected.',
    )]
    public function query(string $sql, int $limit = self::DEFAULT_LIMIT): string
    {
        $statement = $this->normalize($sql);
        $limit = max(1, min(self::MAX_LIMIT, $limit));

        $started = hrtime(true);
        $rows = [];
        $columns = [];
        $truncated = false;

        try {
            $pdo = $this->beginReadOnly();

            try {
                $pdo->exec("SET LOCAL statement_timeout = '5s'");
                $pdo->exec('SET LOCAL ROLE pg_read_all_data');
                $result = $pdo->query($this->limited($statement, $limit));
                if (false === $result) {
                    throw new \RuntimeException('Query failed.');
                }

                for ($index = 0; $index < $result->columnCount(); ++$index) {
                    $meta = $result->getColumnMeta($index);
                    $columns[] = is_array($meta) && is_string($meta['name'] ?? null) ? $meta['name'] : '#'.$index;
                }

                while (is_array($row = $result->fetch(\PDO::FETCH_NUM))) {
                    if (count($rows) === $limit) {
                        $truncated = true;
                        break;
                    }

                    $rows[] = array_map($this->renderCell(...), $row);
                }

                $result->closeCursor();
            } catch (\Throwable $failure) {
                try {
                    $this->rollback($pdo);
                } catch (\PDOException) {
                }

                throw $failure;
            }

            $this->rollback($pdo);
        } catch (\PDOException $exception) {
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }

        return ResponseEncoder::encodeUntrusted([
            'columns' => $columns,
            'rows' => $rows,
            'rowCount' => count($rows),
            'truncated' => $truncated,
            'durationMs' => (int) round((hrtime(true) - $started) / 1_000_000),
        ]);
    }

    private function beginReadOnly(): \PDO
    {
        for ($attempt = 0;; ++$attempt) {
            $pdo = $this->connection->getNativeConnection();
            if (!$pdo instanceof \PDO) {
                throw new \RuntimeException('Expected a PDO connection.');
            }

            try {
                $pdo->exec('START TRANSACTION READ ONLY');

                return $pdo;
            } catch (\PDOException $exception) {
                $this->connection->close();

                if ($attempt > 0) {
                    throw $exception;
                }
            }
        }
    }

    private function rollback(\PDO $pdo): void
    {
        try {
            $pdo->exec('ROLLBACK');
        } catch (\PDOException $exception) {
            $this->connection->close();

            throw $exception;
        }
    }

    private function normalize(string $sql): string
    {
        $statement = trim($sql);
        $statement = rtrim($statement, "; \t\n\r");

        if ('' === $statement) {
            throw new \InvalidArgumentException('Empty SQL statement.');
        }

        if (1 !== preg_match('/^(select|with|explain)\b/i', $statement)) {
            throw new \InvalidArgumentException('Only a single SELECT, WITH or EXPLAIN statement is allowed.');
        }

        if (str_contains($statement, ';')) {
            throw new \InvalidArgumentException('Multiple statements are not allowed (remove ";").');
        }

        $this->assertNoBlockedFunction($statement);

        return $statement;
    }

    private function limited(string $statement, int $limit): string
    {
        if (1 === preg_match('/^explain\b/i', $statement)) {
            return $statement;
        }

        return sprintf("SELECT * FROM (%s\n) AS mate_tools_q LIMIT %d", $statement, $limit + 1);
    }

    private function assertNoBlockedFunction(string $statement): void
    {
        $stripped = preg_replace(['/--[^\n]*/', '/\/\*.*?\*\//s'], ' ', $statement) ?? $statement;

        if (1 === preg_match('/^explain\b(?:\s*\([^)]*\banaly[sz]e\b|\s+(?:\w+\s+)*?analy[sz]e\b)/i', $stripped)) {
            throw new \InvalidArgumentException('EXPLAIN ANALYZE is not allowed.');
        }

        if (1 === preg_match('/\bU&["\']/i', $statement)) {
            throw new \InvalidArgumentException('Unicode escapes (U&) are not allowed.');
        }

        if (1 === preg_match(self::BLOCKED_PATTERN, $statement, $matches)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not allowed.', strtolower($matches[1])));
        }
    }

    private function renderCell(mixed $value): mixed
    {
        if (is_resource($value)) {
            $content = stream_get_contents($value);

            return sprintf('<binary %d bytes>', false === $content ? 0 : strlen($content));
        }

        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                return sprintf('<binary %d bytes>', strlen($value));
            }

            return mb_strlen($value) > self::MAX_CELL_LENGTH
                ? mb_substr($value, 0, self::MAX_CELL_LENGTH).'…'
                : $value;
        }

        if (null === $value || is_scalar($value)) {
            return $value;
        }

        return get_debug_type($value);
    }
}
