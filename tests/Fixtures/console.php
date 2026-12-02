<?php

declare(strict_types=1);

$argv = $_SERVER['argv'] ?? [];
$arguments = is_array($argv) ? array_filter(array_slice($argv, 1), is_string(...)) : [];
$arguments = array_values(
    array_filter($arguments, static fn (string $argument): bool => '--no-interaction' !== $argument),
);
$command = $arguments[0] ?? '';
$synced = defined('MATE_TOOLS_FIXTURE_SYNCED');

switch ($command) {
    case 'lexik:jwt:generate-token':
        $userClass = '';
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, '--user-class=')) {
                $userClass = substr($argument, strlen('--user-class='));
            }
        }
        echo 'token.'.($arguments[1] ?? '').'.'.$userClass."\n";
        break;

    case 'doctrine:migrations:list':
        echo "+------------------------+--------------+\n";
        echo "| Migration              | Status       |\n";
        echo "+------------------------+--------------+\n";
        echo "| App\\Migrations\\Version20260101000000 | migrated     |\n";
        if (!$synced) {
            echo "| App\\Migrations\\Version20260102000000 | not migrated |\n";
            echo "| App\\Migrations\\Version20250101000000 | migrated, not available |\n";
        }
        echo "+------------------------+--------------+\n";
        break;

    case 'doctrine:schema:validate':
        if ($synced) {
            echo "[OK] The mapping files are correct.\n";
            break;
        }
        if (defined('MATE_TOOLS_FIXTURE_CRASH')) {
            fwrite(STDERR, "In Connection.php line 1: connection refused\n");
            exit(1);
        }

        fwrite(STDERR, "Mapping\n-------\n\n [FAIL] The entity-class App\\Entity\\Foo mapping is invalid:\n");
        fwrite(STDERR, "* The field App\\Entity\\Foo#bar is on the inverse side\n");
        exit(1);

    case 'doctrine:schema:update':
        if (!$synced) {
            echo "ALTER TABLE foo ADD bar INT NOT NULL;\n";
            echo "CREATE INDEX idx_foo_bar ON foo (bar);\n";
        }
        break;

    case 'fail':
        fwrite(STDERR, "boom\n");
        exit(3);

    default:
        fwrite(STDERR, sprintf('Command "%s" is not defined.', $command)."\n");
        exit(1);
}
