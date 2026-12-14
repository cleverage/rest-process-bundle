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

use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Paginated API of the functional tests (MockHttpClient factory): pages 1 to 3 hold one item each, page 4 fails
 * with a "503 Service Unavailable".
 */
final class PaginatedApi
{
    public function __invoke(string $method, string $url): MockResponse
    {
        parse_str((string) parse_url($url, \PHP_URL_QUERY), $query);
        $page = is_numeric($query['page'] ?? null) ? (int) $query['page'] : 1;

        if ($page > 3) {
            return new MockResponse('{"error":"unavailable"}', ['http_code' => 503]);
        }

        return new MockResponse(json_encode(['data' => ["item {$page}"]], \JSON_THROW_ON_ERROR));
    }
}
