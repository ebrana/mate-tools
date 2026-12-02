<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Profiler;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Doctrine\Persistence\ManagerRegistry;
use Ebrana\MateTools\Profiler\CompactDoctrineCollectorFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Doctrine\Middleware\Debug\DebugDataHolder;
use Symfony\Bridge\Doctrine\Middleware\Debug\Query;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class CompactDoctrineCollectorFormatterTest extends TestCase
{
    /**
     * @param list<string> $queries
     */
    #[DataProvider('provideTableExtractionCases')]
    public function testTableExtraction(string $expectedTable, array $queries = []): void
    {
        $result = $this->format($queries);

        self::assertSame($expectedTable, $result['by_table'][0]['table']);
    }

    public static function provideTableExtractionCases(): \Generator
    {
        yield 'select' => ['expectedTable' => 'product', 'queries' => ['SELECT p.id FROM product p WHERE p.id = ?']];
        yield 'update' => ['expectedTable' => 'product', 'queries' => ['UPDATE product SET name = ?']];
        yield 'insert into' => ['expectedTable' => 'product', 'queries' => ['INSERT INTO product (id) VALUES (?)']];
        yield 'delete from' => ['expectedTable' => 'product', 'queries' => ['DELETE FROM product WHERE id = ?']];
        yield 'double quoted name' => ['expectedTable' => 'order', 'queries' => ['SELECT * FROM "order" o']];
        yield 'schema qualified' => [
            'expectedTable' => 'public.product',
            'queries' => ['SELECT * FROM public.product'],
        ];
        yield 'no table' => ['expectedTable' => '?', 'queries' => ['SELECT 1']];
    }

    public function testRepeatedStatementsAndWhitespaceNormalisation(): void
    {
        $result = $this->format([
            'SELECT * FROM product WHERE id = ?',
            "SELECT *\n  FROM product   WHERE id = ?",
            'SELECT * FROM category',
        ]);

        self::assertSame(3, $result['query_count']);
        self::assertSame(2, $result['distinct_statements']);
        self::assertCount(1, $result['repeated']);
        self::assertSame(2, $result['repeated'][0]['count']);
        self::assertSame('product', $result['repeated'][0]['table']);
        self::assertSame('SELECT * FROM product WHERE id = ?', $result['repeated'][0]['sql']);
        self::assertSame(['product', 'category'], array_column($result['by_table'], 'table'));
        self::assertFalse($result['truncated']);
    }

    public function testRepeatedIsTruncatedAfterTen(): void
    {
        $queries = [];
        for ($i = 1; $i <= 11; ++$i) {
            $queries[] = sprintf('SELECT * FROM t%d', $i);
            $queries[] = sprintf('SELECT * FROM t%d', $i);
        }

        $result = $this->format($queries);

        self::assertCount(10, $result['repeated']);
        self::assertTrue($result['truncated']);
    }

    public function testTablesAreTruncatedAfterFifteen(): void
    {
        $queries = [];
        for ($i = 1; $i <= 16; ++$i) {
            $queries[] = sprintf('SELECT * FROM t%d', $i);
        }

        $result = $this->format($queries);

        self::assertCount(15, $result['by_table']);
        self::assertSame([], $result['repeated']);
        self::assertTrue($result['truncated']);
    }

    public function testEmptyInput(): void
    {
        $result = $this->format([]);

        self::assertSame(0, $result['query_count']);
        self::assertSame(0, $result['distinct_statements']);
        self::assertSame([], $result['by_table']);
        self::assertSame([], $result['repeated']);
        self::assertFalse($result['truncated']);
    }

    public function testParameterValuesAreNeverOutput(): void
    {
        $sql = 'SELECT * FROM customer WHERE email = ?';
        $result = $this->format([$sql, $sql], 'secret@example.com');

        self::assertStringNotContainsString('secret@example.com', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertSame(2, $result['repeated'][0]['count']);
    }

    /**
     * @param list<string> $sqls
     *
     * @return array<string, mixed>
     */
    private function format(array $sqls, ?string $param = null): array
    {
        $holder = new DebugDataHolder();
        foreach ($sqls as $sql) {
            $query = new Query($sql);
            if (null !== $param) {
                $query->setValue(1, $param, 2);
            }
            $query->start();
            $query->stop();
            $holder->addQuery('default', $query);
        }

        $collector = new DoctrineDataCollector($this->createStub(ManagerRegistry::class), false, $holder);
        $collector->collect(new Request(), new Response());

        return (new CompactDoctrineCollectorFormatter())->format($collector);
    }
}
