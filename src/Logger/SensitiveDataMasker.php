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

namespace CleverAge\RestProcessBundle\Logger;

/**
 * Masks the credentials of the request and response data before logging them: the logs can be stored and displayed
 * elsewhere (e.g. by the UI bundle, to every user).
 *
 * @internal
 */
final class SensitiveDataMasker
{
    public const string MASK = '***';

    /**
     * Names of the keys (header names, data and URL parameters keys) whose value is masked.
     */
    private const string SENSITIVE_KEY_PATTERN = '/authorization|cookie|password|passwd|secret|token|api[-_.]?key|signature|credential|session/i';

    /**
     * @param array<mixed> $data
     *
     * @return array<mixed>
     */
    public static function mask(array $data): array
    {
        foreach ($data as $key => $value) {
            if (\is_string($key) && null !== $value && preg_match(self::SENSITIVE_KEY_PATTERN, $key)) {
                $data[$key] = self::MASK;
            } elseif (\is_array($value)) {
                $data[$key] = self::mask($value);
            } elseif (\is_string($value) && \is_int($key)) {
                // Header given as a "Name: value" string
                $data[$key] = self::maskHeaderLine($value);
            }
        }

        return $data;
    }

    /**
     * Names of the query parameters whose value is also masked in a URL: short names often used for keys and
     * signatures, too common as parts of other names to be added to SENSITIVE_KEY_PATTERN.
     */
    private const string SENSITIVE_QUERY_PARAMETER_PATTERN = '/^(key|sig|auth|jwt|access[-_.]?key)$/i';

    /**
     * Masks the user info of a URL (a user name may be a token) and the values of its sensitive query parameters, e.g.
     * a "next" link given by an API response ("?private_token=..." becomes "?private_token=***"); also applies to the
     * URLs of a "Link" header and of a message (e.g. of a transport error).
     */
    public static function maskUrl(string $url): string
    {
        $url = preg_replace('#((?:^|[<\s"\'])[a-z][a-z\d+.-]*://)[^/?\#@<>\s"\']*@#i', '$1'.self::MASK.'@', $url) ?? $url;

        return preg_replace_callback(
            '/([?&;])([^=&;#<>\s"\']+)=([^&;#<>\s"\']*)/',
            static function (array $matches): string {
                $name = rawurldecode($matches[2]);

                return preg_match(self::SENSITIVE_KEY_PATTERN, $name) || preg_match(self::SENSITIVE_QUERY_PARAMETER_PATTERN, $name)
                    ? $matches[1].$matches[2].'='.self::MASK
                    : $matches[0];
            },
            $url
        ) ?? $url;
    }

    private static function maskHeaderLine(string $line): string
    {
        if (!preg_match('/^([\w-]+)\s*:/', $line, $matches) || !preg_match(self::SENSITIVE_KEY_PATTERN, $matches[1])) {
            return $line;
        }

        return $matches[1].': '.self::MASK;
    }
}
