<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Http;

use Symfony\Component\HttpClient\HttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class HttpClientFactory
{
    public static function create(string $baseUri): HttpClientInterface
    {
        $local = self::isLocalHost($baseUri);

        return HttpClient::create([
            'verify_peer' => !$local,
            'verify_host' => !$local,
            'timeout' => 30,
            'max_redirects' => 0,
        ]);
    }

    public static function isLocalHost(string $baseUri): bool
    {
        $host = (string) parse_url($baseUri, PHP_URL_HOST);

        return in_array($host, ['localhost', '127.0.0.1'], true) || str_ends_with($host, '.loc');
    }
}
