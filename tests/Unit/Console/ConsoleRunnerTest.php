<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Console;

use Ebrana\MateTools\Console\ConsoleCommandFailed;
use Ebrana\MateTools\Console\ConsoleRunner;
use PHPUnit\Framework\TestCase;

class ConsoleRunnerTest extends TestCase
{
    public function testRunReturnsOutput(): void
    {
        $output = $this->runner()->run(['lexik:jwt:generate-token', 'bob']);

        self::assertSame("token.bob.\n", $output);
    }

    public function testFailureCarriesExitCodeAndOutput(): void
    {
        try {
            $this->runner()->run(['fail']);
            self::fail('Expected ConsoleCommandFailed.');
        } catch (ConsoleCommandFailed $exception) {
            self::assertSame('fail', $exception->command);
            self::assertSame(3, $exception->exitCode);
            self::assertSame('boom', $exception->output);
        }
    }

    private function runner(): ConsoleRunner
    {
        return new ConsoleRunner(__DIR__, dirname(__DIR__, 2).'/Fixtures/console.php');
    }
}
