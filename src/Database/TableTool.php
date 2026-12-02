<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Encoding\ResponseEncoder;

final readonly class TableTool
{
    private const int SIMILAR_LIMIT = 10;

    private const array DELETE_ACTIONS = [
        'a' => 'NO ACTION',
        'r' => 'RESTRICT',
        'c' => 'CASCADE',
        'n' => 'SET NULL',
        'd' => 'SET DEFAULT',
    ];

    private const array KINDS = [
        'r' => 'table',
        'p' => 'partitioned table',
        'v' => 'view',
        'm' => 'materialized view',
        'f' => 'foreign table',
    ];

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * @param string $name Table or view name, e.g. "product"
     */
    #[MateTool(
        name: 'ebr-table',
        title: 'Table schema',
        description: 'Schema of one table or view in the local dev database: kind, columns (native type, nullable, default), '
            .'primaryKey, indexes, foreignKeys and estimatedRows. Unknown name lists similar table and view names.',
    )]
    public function table(string $name): string
    {
        try {
            $schemaManager = $this->connection->createSchemaManager();

            $relkind = $this->connection->fetchOne('SELECT relkind FROM pg_class WHERE oid = to_regclass(?)', [$name]);
            if (!is_string($relkind)) {
                throw new \InvalidArgumentException($this->unknownTableMessage($name));
            }

            $indexes = $schemaManager->listTableIndexes($name);
            $primaryKey = [];
            foreach ($indexes as $index) {
                if ($index->isPrimary()) {
                    $primaryKey = $index->getColumns();
                }
            }

            return ResponseEncoder::encodeUntrusted([
                'kind' => self::KINDS[$relkind] ?? $relkind,
                'columns' => $this->columns($name),
                'primaryKey' => $primaryKey,
                'indexes' => $this->indexes($indexes),
                'foreignKeys' => $this->foreignKeys($schemaManager->listTableForeignKeys($name), $name),
                'estimatedRows' => $this->estimatedRows($name),
            ]);
        } catch (DbalException $exception) {
            throw new \RuntimeException($exception->getMessage(), 0, $exception);
        }
    }

    /**
     * @return list<array{name: string, type: string, nullable: bool, default: mixed}>
     */
    private function columns(string $name): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT a.attname, format_type(a.atttypid, a.atttypmod) AS type, NOT a.attnotnull AS nullable, '
            .'pg_get_expr(d.adbin, d.adrelid) AS "default" '
            .'FROM pg_attribute a '
            .'LEFT JOIN pg_attrdef d ON d.adrelid = a.attrelid AND d.adnum = a.attnum '
            .'WHERE a.attrelid = to_regclass(?) AND a.attnum > 0 AND NOT a.attisdropped '
            .'ORDER BY a.attnum',
            [$name],
        );

        $columns = [];
        foreach ($rows as $row) {
            $columnName = $row['attname'];
            $type = $row['type'];
            if (!is_string($columnName) || !is_string($type)) {
                continue;
            }

            $columns[] = [
                'name' => $columnName,
                'type' => $type,
                'nullable' => (bool) $row['nullable'],
                'default' => $row['default'],
            ];
        }

        return $columns;
    }

    /**
     * @param array<Index> $indexes
     *
     * @return list<array{name: string, columns: list<string>, unique: bool}>
     */
    private function indexes(array $indexes): array
    {
        $result = [];
        foreach ($indexes as $index) {
            $result[] = [
                'name' => $index->getName(),
                'columns' => $index->getColumns(),
                'unique' => $index->isUnique(),
            ];
        }

        return $result;
    }

    /**
     * @param array<ForeignKeyConstraint> $constraints
     *
     * @return list<array{columns: list<string>, references: string, onDelete: string|null}>
     */
    private function foreignKeys(array $constraints, string $name): array
    {
        $deleteActions = $this->deleteActions($name);
        $foreignKeys = [];
        foreach ($constraints as $foreignKey) {
            $foreignKeys[] = [
                'columns' => $foreignKey->getLocalColumns(),
                'references' => sprintf(
                    '%s(%s)',
                    $foreignKey->getForeignTableName(),
                    implode(', ', $foreignKey->getForeignColumns()),
                ),
                'onDelete' => $deleteActions[$foreignKey->getName()] ?? null,
            ];
        }

        return $foreignKeys;
    }

    /**
     * @return array<string, string>
     */
    private function deleteActions(string $name): array
    {
        $rows = $this->connection->fetchAllKeyValue(
            'SELECT conname, confdeltype FROM pg_constraint WHERE contype = ? AND conrelid = to_regclass(?)',
            ['f', $name],
        );

        $actions = [];
        foreach ($rows as $constraint => $deleteType) {
            if (is_string($deleteType) && isset(self::DELETE_ACTIONS[$deleteType])) {
                $actions[(string) $constraint] = self::DELETE_ACTIONS[$deleteType];
            }
        }

        return $actions;
    }

    private function estimatedRows(string $name): int
    {
        $estimate = $this->connection->fetchOne(
            'SELECT reltuples::bigint FROM pg_class WHERE oid = to_regclass(?)',
            [$name],
        );

        return is_numeric($estimate) ? max(0, (int) $estimate) : 0;
    }

    private function unknownTableMessage(string $name): string
    {
        $similar = $this->connection->fetchFirstColumn(
            'SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace '
            ."WHERE n.nspname = current_schema() AND c.relkind IN ('r', 'p', 'v', 'm') AND c.relname ILIKE ? "
            .'ORDER BY c.relname LIMIT '.self::SIMILAR_LIMIT,
            ['%'.addcslashes($name, '%_\\').'%'],
        );

        return sprintf(
            'Unknown table "%s".%s',
            $name,
            [] === $similar ? '' : ' Similar: '.implode(', ', array_filter($similar, is_string(...))).'.',
        );
    }
}
