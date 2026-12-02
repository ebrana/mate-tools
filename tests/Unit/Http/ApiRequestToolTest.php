<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Tests\Unit\Http;

use Ebrana\MateTools\Console\ConsoleRunner;
use Ebrana\MateTools\Http\ApiRequestTool;
use Ebrana\MateTools\Http\BodyPruner;
use Ebrana\MateTools\Profiler\CompactDoctrineCollectorFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\CollectorRegistry;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\ProfilerDataProvider;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

class ApiRequestToolTest extends TestCase
{
    #[DataProvider('provideInvalidCases')]
    public function testInvalidCases(
        string $expectedMessage,
        string $path = '/api/products',
        ?string $auth = null,
        string $baseUri = 'https://app.loc',
        ?string $user = 'bob',
    ): void {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->tool(new MockHttpClient(), $baseUri, $user)->request($path, null, $auth);
    }

    public static function provideInvalidCases(): \Generator
    {
        $pathMessage = 'Parameter "path" must be an absolute app path';

        yield 'no leading slash' => ['expectedMessage' => $pathMessage, 'path' => 'api/products'];
        yield 'protocol relative' => ['expectedMessage' => $pathMessage, 'path' => '//evil.com/x'];
        yield 'whitespace' => ['expectedMessage' => $pathMessage, 'path' => '/api/a b'];
        yield 'query in path' => ['expectedMessage' => $pathMessage, 'path' => '/api/products?a=1'];
        yield 'fragment' => ['expectedMessage' => $pathMessage, 'path' => '/api/products#x'];
        yield 'full url' => ['expectedMessage' => $pathMessage, 'path' => 'https://evil.com/api'];
        yield 'unknown auth' => ['expectedMessage' => 'must be "user" or "none"', 'auth' => 'admin'];
        yield 'user auth on remote host' => [
            'expectedMessage' => 'auth=user is only allowed for a local base URI.',
            'baseUri' => 'https://example.com',
        ];
        yield 'user auth without configured user' => [
            'expectedMessage' => 'mate_tools.api_user',
            'auth' => 'user',
            'user' => null,
        ];
    }

    public function testMissingBaseUriExplainsConfiguration(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('mate_tools.api_base_uri');

        $this->tool(new MockHttpClient(), '', 'bob')->request('/api/products');
    }

    public function testRequestWithConfiguredUserSendsGeneratedToken(): void
    {
        $captured = [];
        $client = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$captured): MockResponse {
                $captured = ['method' => $method, 'url' => $url, 'headers' => $options['normalized_headers']];

                return new MockResponse('{"items":[1,2]}', [
                    'http_code' => 200,
                    'response_headers' => ['content-type' => 'application/json'],
                ]);
            },
        );

        $output = $this->tool($client, 'https://app.loc/', 'bob', 'App\Entity\User')
            ->request('/api/products', '?page=2');
        $result = $this->decode($output);

        self::assertSame('GET', $captured['method']);
        self::assertSame('https://app.loc/api/products?page=2', $captured['url']);
        self::assertSame(
            ['Authorization: Bearer token.bob.App\Entity\User'],
            $captured['headers']['authorization'],
        );
        self::assertSame(200, $result['status']);
        self::assertSame(['items' => [1, 2]], $result['body']);
        self::assertNull($result['profilerToken']);
    }

    public function testRequestWithoutUserSendsNoAuthorization(): void
    {
        $headers = [];
        $client = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$headers): MockResponse {
                $headers = $options['normalized_headers'];

                return new MockResponse('ok', ['response_headers' => ['content-type' => 'text/plain']]);
            },
        );

        $result = $this->decode($this->tool($client, 'https://app.loc', null)->request('/api/ping'));

        self::assertArrayNotHasKey('authorization', $headers);
        self::assertSame('ok', $result['body']);
    }

    public function testUserClassOptionIsOmittedWhenNotConfigured(): void
    {
        $tokenHeader = [];
        $client = new MockHttpClient(
            static function (string $method, string $url, array $options) use (&$tokenHeader): MockResponse {
                $tokenHeader = $options['normalized_headers']['authorization'];

                return new MockResponse('{}', ['response_headers' => ['content-type' => 'application/json']]);
            },
        );

        $this->tool($client, 'https://app.loc', 'bob')->request('/api/ping');

        self::assertSame(['Authorization: Bearer token.bob.'], $tokenHeader);
    }

    private function tool(
        MockHttpClient $client,
        string $baseUri,
        ?string $user,
        ?string $userClass = null,
    ): ApiRequestTool {
        return new ApiRequestTool(
            new ConsoleRunner(sys_get_temp_dir(), dirname(__DIR__, 2).'/Fixtures/console.php'),
            $client,
            new ProfilerDataProvider(sys_get_temp_dir(), new CollectorRegistry()),
            new CompactDoctrineCollectorFormatter(),
            new BodyPruner(),
            $baseUri,
            $user,
            $userClass,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $output): array
    {
        $decoded = ResponseEncoder::decode($output);
        self::assertIsArray($decoded);
        self::assertIsArray($decoded['untrusted_data']);

        /** @var array<string, mixed> $data */
        $data = $decoded['untrusted_data'];

        return $data;
    }
}
