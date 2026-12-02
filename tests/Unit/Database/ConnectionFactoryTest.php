<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Database;

use Ebrana\MateTools\Database\ConnectionFactory;
use PHPUnit\Framework\TestCase;

class ConnectionFactoryTest extends TestCase
{
    public function testUrlIsParsedIntoPgsqlParams(): void
    {
        $params = ConnectionFactory::create(['url' => 'postgresql://bob:secret@db.local:5433/shop?charset=utf8'])
            ->getParams();

        self::assertSame(
            ['driver' => 'pdo_pgsql', 'host' => 'db.local', 'port' => 5433, 'user' => 'bob', 'dbname' => 'shop'],
            [
                'driver' => $params['driver'] ?? null,
                'host' => $params['host'] ?? null,
                'port' => $params['port'] ?? null,
                'user' => $params['user'] ?? null,
                'dbname' => $params['dbname'] ?? null,
            ],
        );
        self::assertSame('secret', $params['password'] ?? null);
    }

    public function testExplicitParamsOverrideUrl(): void
    {
        $params = ConnectionFactory::create([
            'url' => 'postgresql://bob@db.local/shop',
            'host' => 'other',
            'port' => '6543',
        ])->getParams();

        self::assertSame('other', $params['host'] ?? null);
        self::assertSame(6543, $params['port'] ?? null);
    }

    public function testMissingHostAndUrlIsRejected(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('mate_tools.database');

        ConnectionFactory::create(['url' => null]);
    }

    public function testSeparateParamsWithoutUrl(): void
    {
        $params = ConnectionFactory::create(['host' => 'h', 'user' => 'u', 'password' => 'p', 'dbname' => 'd'])
            ->getParams();

        self::assertSame(
            ['driver' => 'pdo_pgsql', 'host' => 'h', 'user' => 'u', 'password' => 'p', 'dbname' => 'd'],
            $params,
        );
    }
}
