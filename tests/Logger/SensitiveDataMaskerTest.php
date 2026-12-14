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

namespace CleverAge\RestProcessBundle\Tests\Logger;

use CleverAge\RestProcessBundle\Logger\SensitiveDataMasker;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(SensitiveDataMasker::class)]
class SensitiveDataMaskerTest extends TestCase
{
    public function testMask(): void
    {
        self::assertSame(
            [
                'url' => '/books/{id}',
                'headers' => [
                    'Authorization' => '***',
                    'X-Api-Key' => '***',
                    'Cookie' => '***',
                    'Accept' => 'application/json',
                    0 => 'Proxy-Authorization: ***',
                    1 => 'X-Request-Id: 42',
                ],
                'url_parameters' => ['id' => 1, 'access_token' => '***'],
                'data' => ['user' => ['login' => 'john', 'password' => '***'], 'client_secret' => '***', 'token' => null],
            ],
            SensitiveDataMasker::mask([
                'url' => '/books/{id}',
                'headers' => [
                    'Authorization' => 'Bearer secret',
                    'X-Api-Key' => 'secret',
                    'Cookie' => 'PHPSESSID=secret',
                    'Accept' => 'application/json',
                    0 => 'Proxy-Authorization: Basic secret',
                    1 => 'X-Request-Id: 42',
                ],
                'url_parameters' => ['id' => 1, 'access_token' => 'secret'],
                'data' => ['user' => ['login' => 'john', 'password' => 'secret'], 'client_secret' => 'secret', 'token' => null],
            ])
        );
    }

    public function testResponseHeaders(): void
    {
        self::assertSame(
            ['set-cookie' => '***', 'content-type' => ['application/json']],
            SensitiveDataMasker::mask(['set-cookie' => ['session=secret'], 'content-type' => ['application/json']])
        );
    }

    public function testMaskUrl(): void
    {
        self::assertSame(
            'https://***@example.com/api/books?private_token=***&page=2&X-Amz-Signature=***&key=***&sig=***&monkey=1#top',
            SensitiveDataMasker::maskUrl('https://user:pass@example.com/api/books?private_token=SECRET&page=2&X-Amz-Signature=SECRET&key=SECRET&sig=SECRET&monkey=1#top')
        );
        self::assertSame('/books?page=2', SensitiveDataMasker::maskUrl('/books?page=2'));
        self::assertSame('https://***@example.com/api', SensitiveDataMasker::maskUrl('https://TOKEN@example.com/api'));
        self::assertSame('https://example.com/api?a=1;token=***;jwt=***&access_key=***', SensitiveDataMasker::maskUrl('https://example.com/api?a=1;token=SECRET;jwt=SECRET&access_key=SECRET'));
        // Message of a transport error
        self::assertSame(
            'Idle timeout reached for "https://***@example.com/api/books?private_token=***&page=2".',
            SensitiveDataMasker::maskUrl('Idle timeout reached for "https://TOKEN@example.com/api/books?private_token=SECRET&page=2".')
        );
        self::assertSame('https://example.com/api/books?email=a@b.c', SensitiveDataMasker::maskUrl('https://example.com/api/books?email=a@b.c'));
        self::assertSame(
            '<https://***@example.com/api/books?api_key=***&page=2>; rel="next"',
            SensitiveDataMasker::maskUrl('<https://TOKEN@example.com/api/books?api_key=SECRET&page=2>; rel="next"')
        );
    }
}
