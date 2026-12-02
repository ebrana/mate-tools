<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Schema;

use Ebrana\MateTools\Console\ConsoleCommandFailed;
use Ebrana\MateTools\Console\ConsoleRunner;
use Ebrana\MateTools\Console\ValueFormatter;
use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Encoding\ResponseEncoder;

final readonly class DbStatusTool
{
    private const int MAX_LIST = 20;
    private const int MAPPING_FAILURE_EXIT_CODE = 1;
    private const int MAX_STATEMENTS = 10;
    private const int MAX_STATEMENT_LENGTH = 200;

    public function __construct(
        private ConsoleRunner $console,
    ) {
    }

    #[MateTool(
        name: 'ebr-db-status',
        title: 'DB status',
        description: 'Is the local DB in sync? One call: pending and executed-unavailable '
            .'migration names, ORM mapping validity, and the schema diff vs the database '
            .'(statement count, first statements). Takes roughly 10-20 s (three console boots). '
            .'Read-only (never applies anything).',
    )]
    public function status(): string
    {
        $migrations = $this->migrations();
        $mapping = $this->mapping();
        $schema = $this->schema();

        return ResponseEncoder::encodeUntrusted([
            'migrations' => $migrations,
            'mapping' => $mapping,
            'schema' => $schema,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function migrations(): array
    {
        $output = $this->console->run(['doctrine:migrations:list', '--no-ansi']);
        $pending = [];
        $executedUnavailable = [];
        $parsed = 0;

        foreach (explode("\n", $output) as $line) {
            $cells = array_map('trim', explode('|', $line));
            $name = $cells[1] ?? '';
            if (1 !== preg_match('/^[\w\\\\]+\\\\Version\d+$/', $name)) {
                continue;
            }

            ++$parsed;
            match ($cells[2] ?? '') {
                'not migrated' => $pending[] = $name,
                'migrated, not available' => $executedUnavailable[] = $name,
                default => null,
            };
        }

        if (0 === $parsed) {
            throw new \RuntimeException('could not parse migrations:list output');
        }

        return [
            'pending' => array_slice($pending, 0, self::MAX_LIST),
            'executedUnavailable' => array_slice($executedUnavailable, 0, self::MAX_LIST),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapping(): array
    {
        try {
            $this->console->run(['doctrine:schema:validate', '--skip-sync', '--no-ansi']);

            return ['valid' => true, 'errors' => []];
        } catch (ConsoleCommandFailed $exception) {
            if (self::MAPPING_FAILURE_EXIT_CODE !== $exception->exitCode) {
                throw $exception;
            }

            $errors = [];
            foreach (explode("\n", $exception->output) as $line) {
                $line = trim($line);
                if (str_starts_with($line, '*') || str_contains($line, '[FAIL]') || str_contains($line, '[ERROR]')) {
                    $errors[] = ValueFormatter::truncate($line, self::MAX_STATEMENT_LENGTH);
                }
            }
            if ([] === $errors) {
                throw $exception;
            }

            return [
                'valid' => false,
                'errors' => array_slice($errors, 0, self::MAX_LIST),
            ];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function schema(): array
    {
        $output = $this->console->run(['doctrine:schema:update', '--dump-sql', '--no-ansi']);
        $statements = [];

        foreach (explode("\n", $output) as $line) {
            $line = trim($line);
            if (str_ends_with($line, ';')) {
                $statements[] = $line;
            }
        }

        return [
            'inSync' => [] === $statements,
            'statementCount' => count($statements),
            'statements' => array_map(
                static fn (string $statement): string => ValueFormatter::truncate(
                    $statement,
                    self::MAX_STATEMENT_LENGTH,
                ),
                array_slice($statements, 0, self::MAX_STATEMENTS),
            ),
        ];
    }
}
