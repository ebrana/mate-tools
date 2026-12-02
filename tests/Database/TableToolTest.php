<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Database;

use Ebrana\MateTools\Database\TableTool;

class TableToolTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        $connection = $this->connection();
        $this->dropTables();
        $connection->executeStatement('CREATE TABLE mate_tools_parent (id int PRIMARY KEY, code varchar(20) NOT NULL)');
        $connection->executeStatement('CREATE UNIQUE INDEX mate_tools_parent_code ON mate_tools_parent (code)');
        $connection->executeStatement(
            'CREATE TABLE mate_tools_child (id int PRIMARY KEY, '
            .'parent_id int REFERENCES mate_tools_parent (id) ON DELETE CASCADE)',
        );
    }

    protected function tearDown(): void
    {
        $this->dropTables();

        parent::tearDown();
    }

    public function testKnownTable(): void
    {
        $result = $this->decode((new TableTool($this->connection()))->table('mate_tools_child'));

        self::assertSame(['id', 'parent_id'], array_column($result['columns'], 'name'));
        self::assertSame('table', $result['kind']);
        self::assertSame(['integer', 'integer'], array_column($result['columns'], 'type'));
        self::assertSame(['id'], $result['primaryKey']);
        self::assertNotEmpty($result['indexes']);
        self::assertSame(['parent_id'], $result['foreignKeys'][0]['columns']);
        self::assertSame('mate_tools_parent(id)', $result['foreignKeys'][0]['references']);
        self::assertSame('CASCADE', $result['foreignKeys'][0]['onDelete']);
        self::assertArrayHasKey('estimatedRows', $result);
    }

    public function testViewIsDescribedWithNativeTypes(): void
    {
        $this->connection()->executeStatement('CREATE VIEW mate_tools_view AS SELECT id, code FROM mate_tools_parent');

        $result = $this->decode((new TableTool($this->connection()))->table('mate_tools_view'));

        self::assertSame('view', $result['kind']);
        self::assertSame(['id', 'code'], array_column($result['columns'], 'name'));
        self::assertSame(['integer', 'character varying(20)'], array_column($result['columns'], 'type'));
        self::assertSame([], $result['primaryKey']);
        self::assertSame([], $result['indexes']);
        self::assertSame([], $result['foreignKeys']);
    }

    public function testEnumAndArrayColumnsUseNativeTypes(): void
    {
        $connection = $this->connection();
        $connection->executeStatement("CREATE TYPE mate_tools_mood AS ENUM ('sad', 'happy')");
        $connection->executeStatement(
            'CREATE TABLE mate_tools_exotic (id int PRIMARY KEY, mood mate_tools_mood NOT NULL DEFAULT \'happy\', tags integer[])',
        );

        $result = $this->decode((new TableTool($connection))->table('mate_tools_exotic'));

        self::assertSame('table', $result['kind']);
        self::assertSame(['integer', 'mate_tools_mood', 'integer[]'], array_column($result['columns'], 'type'));
        self::assertSame([false, true], array_column(array_slice($result['columns'], 1), 'nullable'));
        self::assertSame("'happy'::mate_tools_mood", $result['columns'][1]['default']);
    }

    public function testUnknownTableListsSimilar(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Unknown table "mate_tools_par".*Similar: .*mate_tools_parent/');

        (new TableTool($this->connection()))->table('mate_tools_par');
    }

    private function dropTables(): void
    {
        $connection = $this->connection();
        $connection->executeStatement('DROP VIEW IF EXISTS mate_tools_view');
        $connection->executeStatement('DROP TABLE IF EXISTS mate_tools_exotic');
        $connection->executeStatement('DROP TYPE IF EXISTS mate_tools_mood');
        $connection->executeStatement('DROP TABLE IF EXISTS mate_tools_child');
        $connection->executeStatement('DROP TABLE IF EXISTS mate_tools_parent');
    }
}
