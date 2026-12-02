<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Schema;

use Ebrana\MateTools\Console\ConsoleCommandFailed;
use Ebrana\MateTools\Console\ConsoleRunner;
use Ebrana\MateTools\Schema\DbStatusTool;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;

class DbStatusToolTest extends TestCase
{
    public function testOutOfSyncState(): void
    {
        $result = $this->runStatus('console.php');

        self::assertSame(['App\Migrations\Version20260102000000'], $result['migrations']['pending']);
        self::assertSame(['App\Migrations\Version20250101000000'], $result['migrations']['executedUnavailable']);
        self::assertFalse($result['mapping']['valid']);
        self::assertStringContainsString('inverse side', implode("\n", $result['mapping']['errors']));
        self::assertFalse($result['schema']['inSync']);
        self::assertSame(2, $result['schema']['statementCount']);
        self::assertSame('ALTER TABLE foo ADD bar INT NOT NULL;', $result['schema']['statements'][0]);
    }

    public function testInSyncState(): void
    {
        $result = $this->runStatus('console-synced.php');

        self::assertSame([], $result['migrations']['pending']);
        self::assertSame([], $result['migrations']['executedUnavailable']);
        self::assertTrue($result['mapping']['valid']);
        self::assertTrue($result['schema']['inSync']);
        self::assertSame(0, $result['schema']['statementCount']);
    }

    public function testUnparsableMappingFailureIsRethrown(): void
    {
        $this->expectException(ConsoleCommandFailed::class);
        $this->expectExceptionMessage('connection refused');

        $this->runStatus('console-crash.php');
    }

    /**
     * @return array{
     *     migrations: array{pending: list<string>, executedUnavailable: list<string>},
     *     mapping: array{valid: bool, errors: list<string>},
     *     schema: array{inSync: bool, statementCount: int, statements: list<string>}
     * }
     */
    private function runStatus(string $script): array
    {
        $tool = new DbStatusTool(new ConsoleRunner(__DIR__, dirname(__DIR__, 2).'/Fixtures/'.$script));
        $decoded = ResponseEncoder::decode($tool->status());
        self::assertIsArray($decoded);

        /** @var array{migrations: array{pending: list<string>, executedUnavailable: list<string>}, mapping: array{valid: bool, errors: list<string>}, schema: array{inSync: bool, statementCount: int, statements: list<string>}} $data */
        $data = $decoded['untrusted_data'] ?? $decoded;

        return $data;
    }
}
