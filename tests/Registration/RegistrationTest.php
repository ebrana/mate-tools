<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Registration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

class RegistrationTest extends TestCase
{
    private const string NOT_REGISTERED = 'is not registered as a service';

    private const array EXPECTED_TOOLS = ['ebr-api-request', 'ebr-db-status', 'ebr-log-errors', 'ebr-sql', 'ebr-table'];

    protected function setUp(): void
    {
        if (!is_file($this->root().'/vendor/bin/mate')) {
            self::markTestSkipped('vendor/bin/mate is not installed.');
        }
    }

    public function testToolsAreListed(): void
    {
        $process = $this->mate(['tools:list', '--format=json']);
        $decoded = json_decode($process->getOutput(), true);

        self::assertIsArray($decoded, $process->getOutput().$process->getErrorOutput());
        self::assertIsArray($decoded['tools'] ?? null);

        self::assertSame(0, $process->getExitCode(), $process->getErrorOutput());

        $names = array_values(array_filter(
            array_map(strval(...), array_keys($decoded['tools'])),
            static fn (string $name): bool => in_array($name, self::EXPECTED_TOOLS, true),
        ));
        sort($names);

        self::assertSame(self::EXPECTED_TOOLS, $names);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    #[DataProvider('provideToolCalls')]
    public function testHandlerIsRegistered(string $tool, array $parameters, string $expectedOutput): void
    {
        $process = $this->mate(['tools:call', $tool, '--json='.json_encode($parameters, JSON_THROW_ON_ERROR)]);

        $output = (string) preg_replace('/\s+/', ' ', $process->getOutput().$process->getErrorOutput());

        self::assertStringContainsString($expectedOutput, $output);
        self::assertStringNotContainsString(self::NOT_REGISTERED, $output);
        self::assertStringNotContainsString('could not be compiled', $output);
    }

    public static function provideToolCalls(): \Generator
    {
        yield 'ebr-sql' => [
            'tool' => 'ebr-sql',
            'parameters' => ['sql' => 'DELETE FROM x'],
            'expectedOutput' => 'No database configured',
        ];
        yield 'ebr-table' => [
            'tool' => 'ebr-table',
            'parameters' => ['name' => '__nope__'],
            'expectedOutput' => 'No database configured',
        ];
        yield 'ebr-api-request' => [
            'tool' => 'ebr-api-request',
            'parameters' => ['path' => 'nope'],
            'expectedOutput' => 'API base URI is not configured',
        ];
        yield 'ebr-log-errors' => [
            'tool' => 'ebr-log-errors',
            'parameters' => ['level' => 'NOPE'],
            'expectedOutput' => 'Unknown level "NOPE"',
        ];
        yield 'ebr-db-status' => [
            'tool' => 'ebr-db-status',
            'parameters' => [],
            'expectedOutput' => 'Could not open input file: bin/console',
        ];
    }

    /**
     * @param list<string> $arguments
     */
    private function mate(array $arguments): Process
    {
        $process = new Process([PHP_BINARY, 'vendor/bin/mate', ...$arguments], $this->root());
        $process->setTimeout(120);
        $process->run();

        return $process;
    }

    private function root(): string
    {
        return dirname(__DIR__, 2);
    }
}
