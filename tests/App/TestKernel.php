<?php

declare(strict_types=1);

/*
 * This file is part of the CleverAge/RestProcessBundle package.
 *
 * Copyright (c) Clever-Age
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace CleverAge\RestProcessBundle\Tests\App;

use CleverAge\ProcessBundle\CleverAgeProcessBundle;
use CleverAge\ProcessBundle\Manager\ProcessManagerInterface;
use CleverAge\ProcessBundle\Registry\ProcessConfigurationRegistry;
use CleverAge\ProcessBundle\Registry\TaskRegistry;
use CleverAge\RestProcessBundle\CleverAgeRestProcessBundle;
use CleverAge\RestProcessBundle\Client\Client;
use CleverAge\RestProcessBundle\Registry\ClientRegistry;
use CleverAge\RestProcessBundle\Tests\Fixtures\AttributedClient;
use CleverAge\RestProcessBundle\Tests\Fixtures\CollectorTask;
use CleverAge\RestProcessBundle\Tests\Fixtures\PaginatedApi;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpKernel\Kernel;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

/**
 * Application used by the integration tests: process-bundle and this bundle, with a client declared by tag and one by
 * attribute, in a temporary directory of its own (per PHP process).
 */
final class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new CleverAgeProcessBundle();
        yield new CleverAgeRestProcessBundle();
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return $this->getRunDir().'/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return $this->getRunDir().'/logs';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'validation' => ['email_validation_mode' => 'html5'],
        ]);
        // Not setting it is deprecated since Symfony 7.3: its default value changes in 8.0
        $container->extension('framework', ['property_info' => ['with_constructor_extractor' => true]]);

        $services = $container->services();
        $services->set('app.rest_client', Client::class)
            ->args([service('http_client'), service('logger'), 'app_tagged', 'https://example.com'])
            ->tag('cleverage.rest.client', ['code' => 'app_tagged']);
        $services->set(AttributedClient::class)
            ->autoconfigure()
            ->args([service('http_client'), service('logger'), 'app_attributed', 'https://example.com']);
        // The default logger of the framework writes to the standard error output, mixed with the results of PHPUnit
        $services->set('logger', NullLogger::class);
        // A paginated API answered by a mock HTTP client
        $services->set(PaginatedApi::class);
        $services->set('app.paginated_http_client', MockHttpClient::class)
            ->args([service(PaginatedApi::class), 'https://example.com']);
        $services->set('app.paginated_client', Client::class)
            ->args([service('app.paginated_http_client'), service('logger'), 'app_paginated', 'https://example.com/api'])
            ->tag('cleverage.rest.client', ['code' => 'app_paginated']);
        $services->set(CollectorTask::class)
            ->share(false)
            ->tag('cleverage.task', ['code' => 'test_collector']);
        // Exposed to the tests
        $services->alias('test.client_registry', ClientRegistry::class)->public();
        $services->alias('test.process_manager', ProcessManagerInterface::class)->public();

        // A paginated read failing on page 4, followed by a batch of 2 pages, with each error strategy
        $paginatedProcesses = [];
        foreach (['skip', 'stop'] as $errorStrategy) {
            $paginatedProcesses['test.rest_paginated_'.$errorStrategy] = [
                'tasks' => [
                    'read' => [
                        'task' => 'rest_paginated_request',
                        'options' => [
                            'client' => 'app_paginated',
                            'url' => '/books',
                            'pagination' => ['type' => 'page', 'items_path' => '[data]'],
                        ],
                        'error_strategy' => $errorStrategy,
                        'outputs' => ['batch'],
                        'error_outputs' => ['errors'],
                    ],
                    'batch' => [
                        'task' => 'simple_batch',
                        'options' => ['batch_count' => 2],
                        'outputs' => ['pages'],
                    ],
                    'pages' => ['task' => 'test_collector'],
                    'errors' => ['task' => 'test_collector'],
                ],
            ];
        }

        // Tasks referenced by code (task: <code>)
        $container->extension('cleverage_process', [
            'configurations' => $paginatedProcesses + [
                'test.rest' => [
                    'tasks' => [
                        'request' => [
                            'task' => 'rest_request',
                            'options' => ['client' => 'app_tagged', 'url' => '/'],
                        ],
                    ],
                ],
            ],
        ]);
        $services->alias('test.task_registry', TaskRegistry::class)->public();
        $services->alias('test.process_configuration_registry', ProcessConfigurationRegistry::class)->public();
    }

    private function getRunDir(): string
    {
        return sys_get_temp_dir().'/rest_process_bundle_tests_'.getmypid();
    }
}
