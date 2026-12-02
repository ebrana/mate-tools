<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Log;

use Ebrana\MateTools\Log\LogErrorsTool;
use Ebrana\MateTools\Log\MessageNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Bridge\Monolog\Service\LogParser;
use Symfony\AI\Mate\Bridge\Monolog\Service\LogReader;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;

class LogErrorsToolTest extends TestCase
{
    use ClockSensitiveTrait;

    private const int NOW = 1773576000;

    private string $dir;

    protected function setUp(): void
    {
        self::mockTime(new \DateTimeImmutable('@'.self::NOW));
        $this->dir = sys_get_temp_dir().'/mate-tools-log-'.bin2hex(random_bytes(6));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    public function testGroupingCountsSeenAndSort(): void
    {
        $this->write('dev-'.date('Y-m-d', self::NOW).'.log', [
            $this->line(-300, 'app', 'ERROR', 'Order 11 failed'),
            $this->line(-200, 'app', 'ERROR', 'Order 22 failed'),
            $this->line(-100, 'app', 'CRITICAL', 'Order 33 failed {"secret":"hidden"}'),
            $this->line(-50, 'request', 'ERROR', 'Single problem'),
            $this->line(-40, 'request', 'WARNING', 'Only a warning'),
            $this->line(-30, 'app', 'INFO', 'Just info'),
        ]);

        $result = $this->runTool();

        self::assertSame(4, $result['totalEntries']);
        self::assertSame(2, $result['groupCount']);
        self::assertFalse($result['truncated']);
        self::assertSame('Order <n> failed', $result['groups'][0]['pattern']);
        self::assertSame(3, $result['groups'][0]['count']);
        self::assertSame('CRITICAL', $result['groups'][0]['level']);
        self::assertSame('app', $result['groups'][0]['channel']);
        self::assertSame(date('Y-m-d H:i:s', self::NOW - 300), $result['groups'][0]['firstSeen']);
        self::assertSame(date('Y-m-d H:i:s', self::NOW - 100), $result['groups'][0]['lastSeen']);
        self::assertSame('Single problem', $result['groups'][1]['pattern']);
        self::assertStringNotContainsString('hidden', (string) json_encode($result));
    }

    #[DataProvider('provideLevelCases')]
    public function testMinimumLevel(string $level, int $expectedEntries): void
    {
        $this->write('dev.log', [
            $this->line(-60, 'app', 'WARNING', 'warn'),
            $this->line(-50, 'app', 'ERROR', 'err'),
            $this->line(-40, 'app', 'CRITICAL', 'crit'),
            $this->line(-30, 'app', 'EMERGENCY', 'emerg'),
        ]);

        self::assertSame($expectedEntries, $this->runTool(['level' => $level])['totalEntries']);
    }

    public static function provideLevelCases(): \Generator
    {
        yield 'warning' => ['level' => 'WARNING', 'expectedEntries' => 4];
        yield 'lowercase error' => ['level' => 'error', 'expectedEntries' => 3];
        yield 'critical' => ['level' => 'CRITICAL', 'expectedEntries' => 2];
        yield 'emergency' => ['level' => 'EMERGENCY', 'expectedEntries' => 1];
    }

    public function testSinceExcludesOldEntriesAndFiles(): void
    {
        $this->write('dev.log', [
            $this->line(-7200, 'app', 'ERROR', 'old entry'),
            $this->line(-60, 'app', 'ERROR', 'recent entry'),
        ]);
        $this->write('dev-'.date('Y-m-d', self::NOW - 5 * 86400).'.log', [
            $this->line(-5 * 86400, 'app', 'ERROR', 'ancient entry'),
        ]);

        $result = $this->runTool(['since' => '-1 hour']);

        self::assertSame(1, $result['totalEntries']);
        self::assertSame('recent entry', $result['groups'][0]['pattern']);
        self::assertSame(['dev.log'], $result['files']);
    }

    public function testUntilExcludesNewerEntries(): void
    {
        $this->write('dev.log', [
            $this->line(-8000, 'app', 'ERROR', 'too old'),
            $this->line(-3000, 'app', 'ERROR', 'in window'),
            $this->line(-60, 'app', 'ERROR', 'too new'),
        ]);

        $result = $this->runTool(['since' => '2h', 'until' => '30m']);

        self::assertSame(1, $result['totalEntries']);
        self::assertSame('in window', $result['groups'][0]['pattern']);
    }

    #[DataProvider('provideSinceValues')]
    public function testSinceFormats(string $since, int $expectedEntries): void
    {
        $this->write('dev.log', [
            $this->line(-10 * 86400, 'app', 'ERROR', 'ten days old'),
            $this->line(-3 * 86400, 'app', 'ERROR', 'three days old'),
            $this->line(-2 * 3600, 'app', 'ERROR', 'two hours old'),
            $this->line(-60, 'app', 'ERROR', 'one minute old'),
        ]);

        $result = $this->runTool(['since' => $since]);

        self::assertSame($expectedEntries, $result['totalEntries']);
    }

    public static function provideSinceValues(): \Generator
    {
        yield 'minutes shorthand' => ['since' => '30m', 'expectedEntries' => 1];
        yield 'hours shorthand' => ['since' => '24h', 'expectedEntries' => 2];
        yield 'days shorthand' => ['since' => '7d', 'expectedEntries' => 3];
        yield 'weeks shorthand' => ['since' => '2w', 'expectedEntries' => 4];
        yield 'strtotime string' => ['since' => '-4 days', 'expectedEntries' => 3];
    }

    public function testRotatedFilesAndPlainLogAreMerged(): void
    {
        $this->write('dev-'.date('Y-m-d', self::NOW).'.log', [$this->line(-100, 'app', 'ERROR', 'rotated')]);
        $this->write('dev.log', [$this->line(-50, 'app', 'ERROR', 'plain')]);
        $this->write('prod.log', [$this->line(-50, 'app', 'ERROR', 'other env')]);

        $result = $this->runTool();

        self::assertSame(2, $result['totalEntries']);
        self::assertSame(['dev-'.date('Y-m-d', self::NOW).'.log', 'dev.log'], $result['files']);
    }

    public function testDirectoryMapCoversAllDirectories(): void
    {
        $other = $this->dir.'-second';
        mkdir($other);
        $this->write('dev.log', [$this->line(-100, 'app', 'ERROR', 'first kernel')]);
        file_put_contents($other.'/dev.log', $this->line(-50, 'app', 'ERROR', 'second kernel')."\n");

        try {
            $directories = ['web' => $this->dir, 'worker' => $other];
            $tool = new LogErrorsTool(
                new LogReader(new LogParser(), $directories),
                new MessageNormalizer(),
                $directories,
            );
            $decoded = ResponseEncoder::decode($tool->errors());
        } finally {
            unlink($other.'/dev.log');
            rmdir($other);
        }

        self::assertIsArray($decoded);
        self::assertIsArray($decoded['untrusted_data']);
        self::assertSame(2, $decoded['untrusted_data']['totalEntries']);
        self::assertSame(['dev.log', 'dev.log'], $decoded['untrusted_data']['files']);
    }

    #[DataProvider('provideLimitCases')]
    public function testLimitClampAndTruncated(int $limit, int $expectedGroups, bool $expectedTruncated): void
    {
        $lines = [];
        for ($i = 0; $i < 60; ++$i) {
            $lines[] = $this->line(-100 + $i, 'app', 'ERROR', 'Problem '.str_repeat('x', $i + 1).' here');
        }
        $this->write('dev.log', $lines);

        $result = $this->runTool(['limit' => $limit]);

        self::assertCount($expectedGroups, $result['groups']);
        self::assertSame(60, $result['groupCount']);
        self::assertSame($expectedTruncated, $result['truncated']);
    }

    public static function provideLimitCases(): \Generator
    {
        yield 'small' => ['limit' => 5, 'expectedGroups' => 5, 'expectedTruncated' => true];
        yield 'zero clamped to one' => ['limit' => 0, 'expectedGroups' => 1, 'expectedTruncated' => true];
        yield 'above max clamped to fifty' => ['limit' => 500, 'expectedGroups' => 50, 'expectedTruncated' => true];
    }

    public function testNoMatchingFilesGivesNote(): void
    {
        $result = $this->runTool(['environment' => 'staging']);

        self::assertStringContainsString('No log files found for environment staging', $result['note']);
        self::assertSame([], $result['groups']);
        self::assertSame(0, $result['totalEntries']);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    #[DataProvider('provideInvalidCases')]
    public function testInvalidArguments(array $arguments, string $expectedMessage): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->runTool($arguments);
    }

    public static function provideInvalidCases(): \Generator
    {
        yield 'invalid level' => ['arguments' => ['level' => 'LOUD'], 'expectedMessage' => 'Unknown level "LOUD"'];
        yield 'invalid environment' => [
            'arguments' => ['environment' => '../etc'],
            'expectedMessage' => 'Invalid environment.',
        ];
        yield 'invalid until' => ['arguments' => ['until' => 'not a date'], 'expectedMessage' => 'Cannot parse until'];
        yield 'until before since' => [
            'arguments' => ['since' => '30m', 'until' => '2h'],
            'expectedMessage' => 'Until must not be earlier than since',
        ];
        yield 'invalid since' => ['arguments' => ['since' => 'not a date'], 'expectedMessage' => 'Cannot parse since'];
    }

    /**
     * @param array<string, mixed> $arguments
     *
     * @return array<string, mixed>
     */
    private function runTool(array $arguments = []): array
    {
        $tool = new LogErrorsTool(new LogReader(new LogParser(), $this->dir), new MessageNormalizer(), $this->dir);
        $decoded = ResponseEncoder::decode($tool->errors(...$arguments));
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['untrusted_data']);

        /** @var array<string, mixed> $data */
        $data = $decoded['untrusted_data'];

        return $data;
    }

    private function line(int $offsetSeconds, string $channel, string $level, string $message): string
    {
        $date = date('Y-m-d H:i:s', self::NOW + $offsetSeconds);

        return sprintf('[%s] %s.%s: %s [] []', $date, $channel, $level, $message);
    }

    /**
     * @param list<string> $lines
     */
    private function write(string $name, array $lines): void
    {
        file_put_contents($this->dir.'/'.$name, implode("\n", $lines)."\n");
    }
}
