<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Ebrana\MateTools\Console\ConsoleRunner;
use Ebrana\MateTools\Database\ConnectionFactory;
use Ebrana\MateTools\Database\SqlTool;
use Ebrana\MateTools\Database\TableTool;
use Ebrana\MateTools\Http\ApiRequestTool;
use Ebrana\MateTools\Http\BodyPruner;
use Ebrana\MateTools\Http\HttpClientFactory;
use Ebrana\MateTools\Log\LogErrorsTool;
use Ebrana\MateTools\Log\MessageNormalizer;
use Ebrana\MateTools\Profiler\CompactDoctrineCollectorFormatter;
use Ebrana\MateTools\Schema\DbStatusTool;
use Symfony\AI\Mate\Bridge\Monolog\Service\LogReader;
use Symfony\AI\Mate\Bridge\Symfony\Profiler\Service\ProfilerDataProvider;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Contracts\HttpClient\HttpClientInterface;

return static function (ContainerConfigurator $configurator): void {
    $configurator->parameters()
        ->set('mate_tools.console', 'bin/console')
        ->set('mate_tools.console_memory_limit', '1G')
        ->set('mate_tools.database', ['url' => '%env(default::DATABASE_URL)%'])
        ->set('mate_tools.api_base_uri', '')
        ->set('mate_tools.api_user', null)
        ->set('mate_tools.api_user_class', null);

    $services = $configurator->services();

    $services->set(ConsoleRunner::class)
        ->arg('$projectDir', '%mate.root_dir%')
        ->arg('$console', '%mate_tools.console%')
        ->arg('$memoryLimit', '%mate_tools.console_memory_limit%');

    $services->set(CompactDoctrineCollectorFormatter::class)
        ->tag('ai_mate.profiler_collector_formatter', ['priority' => -100]);

    $services->set('mate_tools.database_connection', Connection::class)
        ->factory([ConnectionFactory::class, 'create'])
        ->arg('$params', '%mate_tools.database%');

    $services->set(SqlTool::class)
        ->public()
        ->arg('$connection', new Reference('mate_tools.database_connection'));

    $services->set(TableTool::class)
        ->public()
        ->arg('$connection', new Reference('mate_tools.database_connection'));

    $services->set(DbStatusTool::class)
        ->public()
        ->arg('$console', new Reference(ConsoleRunner::class));

    $services->set('mate_tools.http_client')
        ->class(HttpClientInterface::class)
        ->factory([HttpClientFactory::class, 'create'])
        ->arg('$baseUri', '%mate_tools.api_base_uri%');

    $services->set(BodyPruner::class);

    $services->set(ApiRequestTool::class)
        ->public()
        ->arg('$console', new Reference(ConsoleRunner::class))
        ->arg('$httpClient', new Reference('mate_tools.http_client'))
        ->arg('$profiler', new Reference(ProfilerDataProvider::class))
        ->arg('$dbFormatter', new Reference(CompactDoctrineCollectorFormatter::class))
        ->arg('$pruner', new Reference(BodyPruner::class))
        ->arg('$baseUri', '%mate_tools.api_base_uri%')
        ->arg('$user', '%mate_tools.api_user%')
        ->arg('$userClass', '%mate_tools.api_user_class%');

    $services->set(MessageNormalizer::class);

    $services->set(LogErrorsTool::class)
        ->public()
        ->arg('$reader', new Reference(LogReader::class))
        ->arg('$normalizer', new Reference(MessageNormalizer::class))
        ->arg('$logDirectory', '%ai_mate_monolog.log_dir%');
};
