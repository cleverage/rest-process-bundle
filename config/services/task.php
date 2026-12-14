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

namespace Symfony\Component\DependencyInjection\Loader\Configurator;

use CleverAge\RestProcessBundle\Task\PaginatedRequestTask;
use CleverAge\RestProcessBundle\Task\RequestTask;

return static function (ContainerConfigurator $container): void {
    $services = $container->services();

    $services->set(PaginatedRequestTask::class)
        ->share(false)
        ->args([
            service('logger'),
            service('cleverage_rest_process.registry.client'),
            service('property_accessor'),
        ])
        ->tag('monolog.logger', ['channel' => 'cleverage_process_task'])
        ->tag('cleverage.task', ['code' => 'rest_paginated_request']);

    $services->set(RequestTask::class)
        ->share(false)
        ->args([
            service('logger'),
            service('cleverage_rest_process.registry.client'),
        ])
        ->tag('monolog.logger', ['channel' => 'cleverage_process_task'])
        ->tag('cleverage.task', ['code' => 'rest_request']);
};
