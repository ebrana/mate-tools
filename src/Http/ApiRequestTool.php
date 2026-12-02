<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Http;

use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use Ebrana\MateTools\Console\ConsoleRunner;
use Ebrana\MateTools\Profiler\CompactDoctrineCollectorFormatter;
use Symfony\AI\Mate\Attribute\MateTool;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\ProfilerDataProvider;
use Symfony\AI\Mate\Encoding\ResponseEncoder;
use Symfony\Component\ErrorHandler\Exception\FlattenException;
use Symfony\Component\HttpKernel\DataCollector\ExceptionDataCollector;
use Symfony\Component\HttpKernel\Profiler\Profile;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final readonly class ApiRequestTool
{
    private const int PROFILE_ATTEMPTS = 6;
    private const int PROFILE_WAIT_MICROSECONDS = 250_000;

    public function __construct(
        private ConsoleRunner $console,
        private HttpClientInterface $httpClient,
        private ProfilerDataProvider $profiler,
        private CompactDoctrineCollectorFormatter $dbFormatter,
        private BodyPruner $pruner,
        private string $baseUri,
        private ?string $user = null,
        private ?string $userClass = null,
    ) {
    }

    /**
     * @param string      $path  Absolute app path, e.g. /api/products
     * @param string|null $query Query string without the leading "?", e.g. itemsPerPage=5
     * @param string|null $auth  "user" (fresh JWT of the configured user) or "none"; default "user" when a user is
     *                           configured, otherwise "none"
     */
    #[MateTool(
        name: 'ebr-api-request',
        title: 'API request',
        description: 'GET-only request to the running app (optionally as the configured user with a fresh JWT). '
            .'Returns status, pruned body, profilerToken and the compact SQL summary and exception of that '
            .'request profile in one call.',
    )]
    public function request(string $path, ?string $query = null, ?string $auth = null): string
    {
        if ('' === trim($this->baseUri)) {
            throw new \RuntimeException('The API base URI is not configured. Set "mate_tools.api_base_uri" in mate/config.php.');
        }

        $this->assertPath($path);
        $auth ??= null === $this->user ? 'none' : 'user';
        if (!in_array($auth, ['user', 'none'], true)) {
            throw new \InvalidArgumentException('Parameter "auth" must be "user" or "none".');
        }

        if ('user' === $auth && null === $this->user) {
            throw new \InvalidArgumentException('auth=user needs "mate_tools.api_user" set in mate/config.php; use auth=none.');
        }

        if ('user' === $auth && !HttpClientFactory::isLocalHost($this->baseUri)) {
            throw new \InvalidArgumentException('auth=user is only allowed for a local base URI.');
        }

        $headers = ['Accept' => 'application/ld+json, application/json'];
        if ('user' === $auth) {
            $headers['Authorization'] = 'Bearer '.$this->generateToken();
        }

        $url = rtrim($this->baseUri, '/').$path;
        $query = null === $query ? '' : ltrim(trim($query), '?');
        if ('' !== $query) {
            $url .= '?'.$query;
        }

        $started = hrtime(true);

        try {
            $response = $this->httpClient->request('GET', $url, ['headers' => $headers]);
            $status = $response->getStatusCode();
            $content = $response->getContent(false);
            $responseHeaders = $response->getHeaders(false);
        } catch (HttpClientException $exception) {
            throw new \RuntimeException(sprintf('Request to %s failed: %s', $url, $exception->getMessage()), 0, $exception);
        }

        $durationMs = (int) round((hrtime(true) - $started) / 1_000_000);
        $contentType = $responseHeaders['content-type'][0] ?? '';
        $pruned = $this->pruner->prune($content, str_contains($contentType, 'json'));
        $token = $responseHeaders['x-debug-token'][0] ?? null;

        $result = [
            'status' => $status,
            'contentType' => $contentType,
            'durationMs' => $durationMs,
            'profilerToken' => $token,
        ];

        if (null !== $token) {
            $result += $this->readProfile($token);
        }

        $result += [
            'bodyTruncated' => $pruned['truncated'],
            'body' => $pruned['body'],
        ];

        return ResponseEncoder::encodeUntrusted($result);
    }

    private function assertPath(string $path): void
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || 1 === preg_match('/[\s?#]/', $path)) {
            throw new \InvalidArgumentException('Parameter "path" must be an absolute app path like /api/products (no host, no query string, no whitespace); pass the query via "query".');
        }
    }

    private function generateToken(): string
    {
        $arguments = ['lexik:jwt:generate-token', (string) $this->user];
        if (null !== $this->userClass) {
            $arguments[] = '--user-class='.$this->userClass;
        }

        $output = $this->console->run($arguments);
        $token = (string) preg_replace('/\s+/', '', $output);
        if ('' === $token) {
            throw new \RuntimeException('lexik:jwt:generate-token returned an empty token.');
        }

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function readProfile(string $token): array
    {
        for ($attempt = 0; $attempt < self::PROFILE_ATTEMPTS; ++$attempt) {
            $profileData = $this->profiler->findProfile($token);
            if (null !== $profileData) {
                return $this->summarizeProfile($profileData->getProfile());
            }
            usleep(self::PROFILE_WAIT_MICROSECONDS);
        }

        return ['sql' => null, 'profileNote' => 'profile not found in the profiler storage'];
    }

    /**
     * @return array<string, mixed>
     */
    private function summarizeProfile(Profile $profile): array
    {
        $summary = [];

        if ($profile->hasCollector('exception')) {
            $collector = $profile->getCollector('exception');
            $exception = $collector instanceof ExceptionDataCollector && $collector->hasException()
                ? $collector->getException()
                : null;
            if ($exception instanceof FlattenException) {
                $summary['exception'] = [
                    'class' => $exception->getClass(),
                    'message' => $exception->getMessage(),
                ];
            }
        }

        if ($profile->hasCollector('db')) {
            $collector = $profile->getCollector('db');
            $summary['sql'] = $collector instanceof DoctrineDataCollector
                ? $this->dbFormatter->format($collector)
                : null;
        } else {
            $summary['sql'] = null;
        }

        return $summary;
    }
}
