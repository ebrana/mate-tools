<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;

final readonly class ConnectionFactory
{
    private const array SCHEMES = ['postgres' => 'pdo_pgsql', 'postgresql' => 'pdo_pgsql', 'pgsql' => 'pdo_pgsql'];
    private const array STRING_KEYS = ['host', 'user', 'password', 'dbname', 'charset', 'sslmode', 'application_name'];

    /**
     * @param array<string, mixed> $params DBAL connection parameters, optionally with a "url" DSN
     */
    public static function create(array $params): Connection
    {
        $url = $params['url'] ?? null;
        unset($params['url']);

        if (is_string($url) && '' !== $url) {
            $params = [...(new DsnParser(self::SCHEMES))->parse($url), ...$params];
        }

        if (!isset($params['host']) || !is_string($params['host']) || '' === $params['host']) {
            throw new \RuntimeException('No database configured. Set "mate_tools.database" in mate/config.php, or provide DATABASE_URL (process environment, or "mate.env_file" to load the project .env).');
        }

        $connection = ['driver' => 'pdo_pgsql'];

        foreach (self::STRING_KEYS as $key) {
            if (isset($params[$key]) && is_string($params[$key])) {
                $connection[$key] = $params[$key];
            }
        }

        if (isset($params['port']) && is_numeric($params['port'])) {
            $connection['port'] = (int) $params['port'];
        }

        return DriverManager::getConnection($connection);
    }
}
