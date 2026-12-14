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

namespace CleverAge\RestProcessBundle\Client;

/**
 * Checks that an absolute URL, e.g. a "next" link given by an API response, stays under the base URI of a client: the
 * request sends the headers of the client (credentials), it must not go to another host chosen by the response.
 *
 * @internal
 */
final class UrlOrigin
{
    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /**
     * Whether the URL has a scheme (e.g. "https://api.example.com/books"), rather than a path relative to a base URI.
     */
    public static function isAbsolute(string $url): bool
    {
        return 1 === preg_match('#^[a-z][a-z\d+.-]*://#i', $url);
    }

    /**
     * Same scheme and host (case-insensitive) and port (default ports normalized), no user info, no "." or ".."
     * segment, and a path equal to the base path or under it ("/api" or "/api/...", not "/api-other").
     */
    public static function isUnderBaseUri(string $baseUri, string $url): bool
    {
        $base = parse_url($baseUri);
        $target = parse_url($url);
        if (false === $base || false === $target || !isset($base['scheme'], $base['host'], $target['scheme'], $target['host'])) {
            return false;
        }
        if (isset($target['user']) || isset($target['pass'])) {
            return false;
        }

        $scheme = strtolower($target['scheme']);
        if (strtolower($base['scheme']) !== $scheme || strtolower($base['host']) !== strtolower($target['host'])) {
            return false;
        }
        $defaultPort = self::DEFAULT_PORTS[$scheme] ?? null;
        if (($base['port'] ?? $defaultPort) !== ($target['port'] ?? $defaultPort)) {
            return false;
        }

        $path = $target['path'] ?? '';
        if (self::hasDotSegment($path)) {
            return false;
        }
        $basePath = rtrim($base['path'] ?? '', '/');

        return '' === $basePath || $path === $basePath || str_starts_with($path, $basePath.'/');
    }

    /**
     * Resolves a reference (absolute, network-path, absolute-path or relative-path, RFC 3986 section 5) against the
     * absolute URL of the current request. The "." and ".." segments of a relative-path reference ("./books",
     * "../books") are resolved; those of the other references are kept, and then rejected by isUnderBaseUri().
     */
    public static function resolve(string $currentUrl, string $reference): string
    {
        if (self::isAbsolute($reference)) {
            return $reference;
        }

        $current = parse_url($currentUrl);
        if (false === $current || !isset($current['scheme'], $current['host'])) {
            return $reference;
        }
        if (str_starts_with($reference, '//')) {
            return $current['scheme'].':'.$reference;
        }

        $authority = $current['scheme'].'://'.$current['host'].(isset($current['port']) ? ':'.$current['port'] : '');
        $currentPath = $current['path'] ?? '/';
        if ('' === $reference) {
            return $currentUrl;
        }
        if (str_starts_with($reference, '/')) {
            return $authority.$reference;
        }
        if (str_starts_with($reference, '?')) {
            return $authority.$currentPath.$reference;
        }
        if (str_starts_with($reference, '#')) {
            return $authority.$currentPath.(isset($current['query']) ? '?'.$current['query'] : '').$reference;
        }

        // Relative path: replaces the last segment of the current path
        $merged = substr($currentPath, 0, (int) strrpos($currentPath, '/') + 1).$reference;
        $suffixPosition = strcspn($merged, '?#');

        return $authority.self::removeDotSegments(substr($merged, 0, $suffixPosition)).substr($merged, $suffixPosition);
    }

    /**
     * RFC 3986 section 5.2.4, on an absolute path.
     */
    private static function removeDotSegments(string $path): string
    {
        $output = [];
        $segments = explode('/', $path);
        $last = \count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if ('..' === $segment) {
                if (\count($output) > 1) {
                    array_pop($output);
                }
                if ($index === $last) {
                    $output[] = '';
                }
            } elseif ('.' === $segment) {
                if ($index === $last) {
                    $output[] = '';
                }
            } else {
                $output[] = $segment;
            }
        }

        return implode('/', $output);
    }

    /**
     * Also rejects a backslash and a dot segment with parameters ("..;"): some servers read them as "/" and "..".
     */
    private static function hasDotSegment(string $path): bool
    {
        $path = rawurldecode($path);

        return str_contains($path, '\\') || 1 === preg_match('#(^|/)\.{1,2}(;[^/]*)?(/|$)#', $path);
    }
}
