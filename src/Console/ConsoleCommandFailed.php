<?php

declare(strict_types=1);

namespace Ebrana\MateTools\Console;

final class ConsoleCommandFailed extends \RuntimeException
{
    public function __construct(
        public readonly string $command,
        public readonly int $exitCode,
        public readonly string $output,
    ) {
        parent::__construct(sprintf('Console command %s failed (exit %d): %s', $command, $exitCode, $output));
    }
}
