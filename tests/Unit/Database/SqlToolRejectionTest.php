<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Database;

use Ebrana\MateTools\Database\ConnectionFactory;
use Ebrana\MateTools\Database\SqlTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SqlToolRejectionTest extends TestCase
{
    #[DataProvider('provideRejectedStatements')]
    public function testRejectedStatements(string $sql, string $messagePattern): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches($messagePattern);

        (new SqlTool(ConnectionFactory::create(['host' => 'unused'])))->query($sql);
    }

    public static function provideRejectedStatements(): \Generator
    {
        yield 'delete' => ['sql' => 'DELETE FROM currency', 'messagePattern' => '/Only a single SELECT/'];
        yield 'update' => ['sql' => 'UPDATE currency SET code = 1', 'messagePattern' => '/Only a single SELECT/'];
        yield 'multiple statements' => [
            'sql' => 'SELECT 1; DELETE FROM currency',
            'messagePattern' => '/Multiple statements/',
        ];
        yield 'empty' => ['sql' => '  ;  ', 'messagePattern' => '/Empty SQL/'];
        yield 'pg_read_file' => [
            'sql' => "SELECT pg_read_file('/etc/passwd')",
            'messagePattern' => '/"pg_read_file" is not allowed/',
        ];
        yield 'escape string bypass' => [
            'sql' => "SELECT E'\\'' || pg_read_file('/etc/passwd') || ''",
            'messagePattern' => '/not allowed/',
        ];
        yield 'dollar quoted payload' => [
            'sql' => 'SELECT $$x$$ || pg_read_file($$/etc/passwd$$)',
            'messagePattern' => '/"pg_read_file" is not allowed/',
        ];
        yield 'pg_sleep' => ['sql' => 'SELECT pg_sleep(10)', 'messagePattern' => '/"pg_sleep" is not allowed/'];
        yield 'copy' => ['sql' => "SELECT 'copy'", 'messagePattern' => '/"copy" is not allowed/'];
        yield 'explain analyze' => ['sql' => 'EXPLAIN ANALYZE SELECT 1', 'messagePattern' => '/EXPLAIN ANALYZE/'];
        yield 'explain parenthesized analyze' => [
            'sql' => 'EXPLAIN (ANALYZE) SELECT 1',
            'messagePattern' => '/EXPLAIN ANALYZE/',
        ];
        yield 'explain analyse' => ['sql' => 'EXPLAIN ANALYSE SELECT 1', 'messagePattern' => '/EXPLAIN ANALYZE/'];
        yield 'explain verbose analyze' => [
            'sql' => 'EXPLAIN VERBOSE ANALYZE SELECT 1',
            'messagePattern' => '/EXPLAIN ANALYZE/',
        ];
        yield 'line comment literal bypass' => [
            'sql' => "SELECT '--', pg_read_file('/etc/passwd')",
            'messagePattern' => '/"pg_read_file" is not allowed/',
        ];
        yield 'block comment literal bypass' => [
            'sql' => "SELECT '/*', pg_read_file('/etc/passwd'), '*/'",
            'messagePattern' => '/"pg_read_file" is not allowed/',
        ];
        yield 'unicode escape identifier' => [
            'sql' => "SELECT U&\"pg_read_fil\\0065\"('/etc/passwd')",
            'messagePattern' => '/Unicode escapes/',
        ];
        yield 'sleep variant' => [
            'sql' => "SELECT pg_sleep_for('1 second')",
            'messagePattern' => '/"pg_sleep_for" is not allowed/',
        ];
        yield 'nested sql via xml' => [
            'sql' => "SELECT query_to_xml('select 1', true, false, '')",
            'messagePattern' => '/"query_to_xml" is not allowed/',
        ];
        yield 'log dir listing' => [
            'sql' => 'SELECT * FROM pg_ls_logdir()',
            'messagePattern' => '/"pg_ls_logdir" is not allowed/',
        ];
    }
}
