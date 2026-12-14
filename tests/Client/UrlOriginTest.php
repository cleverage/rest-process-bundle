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

namespace CleverAge\RestProcessBundle\Tests\Client;

use CleverAge\RestProcessBundle\Client\UrlOrigin;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(UrlOrigin::class)]
class UrlOriginTest extends TestCase
{
    public function testIsAbsolute(): void
    {
        self::assertTrue(UrlOrigin::isAbsolute('https://example.com/api'));
        self::assertTrue(UrlOrigin::isAbsolute('HTTP://example.com'));
        self::assertFalse(UrlOrigin::isAbsolute('/books'));
        self::assertFalse(UrlOrigin::isAbsolute('books?url=https://example.com'));
        self::assertFalse(UrlOrigin::isAbsolute('//example.com/api'));
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function provideUrls(): iterable
    {
        yield 'base path' => ['https://example.com/api', 'https://example.com/api', true];
        yield 'under the base path' => ['https://example.com/api', 'https://example.com/api/books?page=2', true];
        yield 'base URI with a trailing slash' => ['https://example.com/api/', 'https://example.com/api/books', true];
        yield 'base URI without path' => ['https://example.com', 'https://example.com/books', true];
        yield 'case-insensitive scheme and host' => ['https://example.com/api', 'HTTPS://Example.COM/api/books', true];
        yield 'explicit default port' => ['https://example.com/api', 'https://example.com:443/api/books', true];
        yield 'explicit default port of the base' => ['http://example.com:80/api', 'http://example.com/api/books', true];
        yield 'same explicit port' => ['http://wiremock:8080/api', 'http://wiremock:8080/api/books', true];
        yield 'other port' => ['https://example.com/api', 'https://example.com:8443/api/books', false];
        yield 'other default port' => ['http://wiremock:8080/api', 'http://wiremock/api/books', false];
        yield 'other scheme' => ['https://example.com/api', 'http://example.com/api/books', false];
        yield 'other host' => ['https://example.com/api', 'https://evil.com/api/books', false];
        yield 'host ending with the base host' => ['https://example.com/api', 'https://example.com.evil.com/api/books', false];
        yield 'user info' => ['https://example.com/api', 'https://example.com@evil.com/api/books', false];
        yield 'user info on the same host' => ['https://example.com/api', 'https://user:pass@example.com/api/books', false];
        yield 'path sharing the prefix' => ['https://example.com/api', 'https://example.com/api-evil/books', false];
        yield 'path outside' => ['https://example.com/api', 'https://example.com/admin', false];
        yield 'dot-dot segment' => ['https://example.com/api', 'https://example.com/api/../admin', false];
        yield 'encoded dot-dot segment' => ['https://example.com/api', 'https://example.com/api/%2e%2e/admin', false];
        yield 'dot segment' => ['https://example.com/api', 'https://example.com/api/./books', false];
        yield 'backslash' => ['https://example.com/api', 'https://example.com/api/x\\..\\..\\admin', false];
        yield 'encoded backslash' => ['https://example.com/api', 'https://example.com/api/..%5cadmin', false];
        yield 'dot-dot segment with parameters' => ['https://example.com/api', 'https://example.com/api/x/..;/admin', false];
        yield 'dots in a name' => ['https://example.com/api', 'https://example.com/api/books..json', true];
        yield 'relative URL' => ['https://example.com/api', '/api/books', false];
        yield 'relative base URI' => ['/api', 'https://example.com/api/books', false];
    }

    #[DataProvider('provideUrls')]
    public function testIsUnderBaseUri(string $baseUri, string $url, bool $expected): void
    {
        self::assertSame($expected, UrlOrigin::isUnderBaseUri($baseUri, $url));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideReferences(): iterable
    {
        yield 'absolute' => ['https://other.com/x', 'https://other.com/x'];
        yield 'network-path' => ['//other.com/x', 'https://other.com/x'];
        yield 'absolute-path' => ['/api/books?page=2', 'https://example.com:8443/api/books?page=2'];
        yield 'query' => ['?page=2', 'https://example.com:8443/api/books/a?page=2'];
        yield 'relative-path' => ['b?page=2', 'https://example.com:8443/api/books/b?page=2'];
        yield 'fragment' => ['#top', 'https://example.com:8443/api/books/a?page=1#top'];
        yield 'empty' => ['', 'https://example.com:8443/api/books/a?page=1'];
        yield 'current directory' => ['./b?page=2', 'https://example.com:8443/api/books/b?page=2'];
        yield 'parent directory' => ['../authors', 'https://example.com:8443/api/authors'];
        yield 'above the root' => ['../../../x', 'https://example.com:8443/x'];
        yield 'trailing dot-dot' => ['..', 'https://example.com:8443/api/'];
        yield 'absolute-path with a dot-dot segment, unchanged' => ['/api/../admin', 'https://example.com:8443/api/../admin'];
    }

    #[DataProvider('provideReferences')]
    public function testResolve(string $reference, string $expected): void
    {
        self::assertSame($expected, UrlOrigin::resolve('https://example.com:8443/api/books/a?page=1', $reference));
    }

    public function testResolveAgainstAnInvalidUrl(): void
    {
        self::assertSame('/books', UrlOrigin::resolve('/api', '/books'));
    }
}
