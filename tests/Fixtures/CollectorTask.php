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

namespace CleverAge\RestProcessBundle\Tests\Fixtures;

use CleverAge\ProcessBundle\Model\ProcessState;
use CleverAge\ProcessBundle\Model\TaskInterface;

/**
 * Keeps the inputs it receives, for the assertions of the functional tests.
 */
final class CollectorTask implements TaskInterface
{
    /** @var array<string, list<mixed>> inputs by task code */
    public static array $inputs = [];

    public function execute(ProcessState $state): void
    {
        self::$inputs[$state->getTaskConfiguration()->getCode()][] = $state->getInput();
    }
}
