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

namespace CleverAge\RestProcessBundle\Tests\Functional;

use CleverAge\ProcessBundle\Exception\ProcessFailedException;
use CleverAge\ProcessBundle\Manager\ProcessManagerInterface;
use CleverAge\RestProcessBundle\Exception\RestRequestException;
use CleverAge\RestProcessBundle\Tests\App\TestKernel;
use CleverAge\RestProcessBundle\Tests\Fixtures\CollectorTask;
use PHPUnit\Framework\Attributes\CoversNothing;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * rest_paginated_request run by the process manager (see TestKernel): the API fails on page 4, the pages are batched
 * by 2 downstream.
 */
#[CoversNothing]
class PaginatedRequestProcessTest extends KernelTestCase
{
    protected function setUp(): void
    {
        CollectorTask::$inputs = [];
    }

    public function testErrorOnAPageWithSkip(): void
    {
        $this->getProcessManager()->execute('test.rest_paginated_skip');

        // The pages read before the error are kept, the last batch is flushed at the end of the iteration
        self::assertSame(
            [
                ['{"data":["item 1"]}', '{"data":["item 2"]}'],
                ['{"data":["item 3"]}'],
            ],
            CollectorTask::$inputs['pages'] ?? null
        );
        self::assertSame(['{"error":"unavailable"}'], CollectorTask::$inputs['errors'] ?? null);
    }

    public function testErrorOnAPageWithStop(): void
    {
        try {
            $this->getProcessManager()->execute('test.rest_paginated_stop');
            self::fail('The process must fail');
        } catch (ProcessFailedException $e) {
            self::assertInstanceOf(RestRequestException::class, $e->getPrevious());
        }

        // The process stops: the page buffered by the batch is not flushed
        self::assertSame([['{"data":["item 1"]}', '{"data":["item 2"]}']], CollectorTask::$inputs['pages'] ?? null);
        self::assertSame(['{"error":"unavailable"}'], CollectorTask::$inputs['errors'] ?? null);
    }

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    private function getProcessManager(): ProcessManagerInterface
    {
        $processManager = self::getContainer()->get('test.process_manager');
        self::assertInstanceOf(ProcessManagerInterface::class, $processManager);

        return $processManager;
    }
}
