<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Database;

use Ebrana\MateTools\Database\ConnectionFactory;
use Ebrana\MateTools\Database\SqlTool;

class SqlToolTest extends DatabaseTestCase
{
    public function testSelectReturnsColumnsRowsAndTruncation(): void
    {
        $tool = new SqlTool($this->connection());

        $result = $this->decode($tool->query('SELECT g AS num, \'x\' AS txt FROM generate_series(1, 5) g', 3));
        self::assertSame(['num', 'txt'], $result['columns']);
        self::assertCount(3, $result['rows']);
        self::assertSame(3, $result['rowCount']);
        self::assertTrue($result['truncated']);

        $result = $this->decode($tool->query('SELECT g FROM generate_series(1, 3) g;', 3));
        self::assertSame(3, $result['rowCount']);
        self::assertFalse($result['truncated']);
    }

    public function testLongCellIsTruncated(): void
    {
        $result = $this->decode(
            (new SqlTool($this->connection()))->query("SELECT repeat('a', 500) AS big"),
        );

        self::assertSame(str_repeat('a', 200).'…', $result['rows'][0][0]);
    }

    public function testExplainWorks(): void
    {
        $output = (new SqlTool($this->connection()))->query('EXPLAIN SELECT 1');

        self::assertStringContainsString('Result', $output);
    }

    public function testQueryRunsAsReadAllDataRole(): void
    {
        $result = $this->decode((new SqlTool($this->connection()))->query('SELECT current_user AS role_name'));

        self::assertSame([['pg_read_all_data']], $result['rows']);
    }

    public function testWritingCteFailsAndKeepsRows(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('CREATE TEMP TABLE mate_tools_probe (id int)');
        $connection->executeStatement('INSERT INTO mate_tools_probe VALUES (1), (2)');

        try {
            (new SqlTool($connection))->query(
                'WITH x AS (DELETE FROM mate_tools_probe RETURNING id) SELECT * FROM x',
            );
            self::fail('Writing CTE must fail.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('data-modifying', $exception->getMessage());
        }

        self::assertEquals(2, $connection->fetchOne('SELECT count(*) FROM mate_tools_probe'));
    }

    public function testQuerySurvivesTerminatedBackend(): void
    {
        $connection = $this->connection();
        $tool = new SqlTool($connection);
        $pid = $connection->fetchOne('SELECT pg_backend_pid()');

        $tool->query('SELECT 1');

        $other = ConnectionFactory::create(['url' => getenv('MATE_TOOLS_TEST_DATABASE_URL')]);
        $other->executeQuery('SELECT pg_terminate_backend(?)', [$pid])->fetchOne();
        $other->close();

        $result = $this->decode($tool->query('SELECT 2 AS two'));

        self::assertSame([[2]], $result['rows']);
    }

    public function testQueryErrorKeepsConnectionUsable(): void
    {
        $connection = $this->connection();
        $tool = new SqlTool($connection);
        $pid = $connection->fetchOne('SELECT pg_backend_pid()');

        try {
            $tool->query('SELECT FROM WHERE');
            self::fail('Syntax error must throw.');
        } catch (\RuntimeException $exception) {
            self::assertStringContainsString('syntax', strtolower($exception->getMessage()));
        }

        $result = $this->decode($tool->query('SELECT pg_backend_pid() AS pid'));

        self::assertSame($pid, $result['rows'][0][0]);
    }
}
