<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Database;

use Doctrine\DBAL\Connection;
use Ebrana\MateTools\Database\ConnectionFactory;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Encoding\ResponseEncoder;

abstract class DatabaseTestCase extends TestCase
{
    private ?Connection $connection = null;

    protected function tearDown(): void
    {
        $this->connection?->close();
        $this->connection = null;
    }

    protected function connection(): Connection
    {
        if (null === $this->connection) {
            $url = getenv('MATE_TOOLS_TEST_DATABASE_URL');
            if (false === $url || '' === $url) {
                self::markTestSkipped('MATE_TOOLS_TEST_DATABASE_URL is not set.');
            }

            $this->connection = ConnectionFactory::create(['url' => $url]);
        }

        return $this->connection;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decode(string $output): array
    {
        $decoded = ResponseEncoder::decode($output);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $data */
        $data = $decoded['untrusted_data'] ?? $decoded;

        return $data;
    }
}
