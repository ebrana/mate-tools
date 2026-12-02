<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Console;

use Symfony\Component\Process\Process;

final readonly class ConsoleRunner
{
    private const float TIMEOUT_SECONDS = 60.0;
    private const int MAX_OUTPUT_LENGTH = 2000;
    private const string TRUNCATED_SUFFIX = '… (truncated)';

    public function __construct(
        private string $projectDir,
        private string $console = 'bin/console',
        private string $memoryLimit = '1G',
    ) {
    }

    /**
     * @param list<string> $arguments
     */
    public function run(array $arguments): string
    {
        $process = new Process(
            [
                PHP_BINARY,
                '-d',
                'memory_limit='.$this->memoryLimit,
                '-d',
                'display_errors=stderr',
                $this->console,
                '--no-interaction',
                ...$arguments,
            ],
            $this->projectDir,
            null,
            null,
            self::TIMEOUT_SECONDS,
        );
        $process->run();

        if (!$process->isSuccessful()) {
            throw new ConsoleCommandFailed($arguments[0] ?? '', (int) $process->getExitCode(), ValueFormatter::truncate(trim(trim($process->getErrorOutput())."\n".trim($process->getOutput())), self::MAX_OUTPUT_LENGTH, self::TRUNCATED_SUFFIX));
        }

        return $process->getOutput();
    }

    /**
     * @param list<string> $arguments
     */
    public function runJson(array $arguments): mixed
    {
        $output = $this->run($arguments);

        try {
            return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new \RuntimeException(sprintf('Console command %s returned invalid JSON (%s): %s', $arguments[0] ?? '', $exception->getMessage(), trim($output)), 0, $exception);
        }
    }
}
