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

namespace CleverAge\RestProcessBundle\Task;

use CleverAge\ProcessBundle\Model\AbstractConfigurableTask;
use CleverAge\ProcessBundle\Model\IterableTaskInterface;
use CleverAge\ProcessBundle\Model\ProcessState;
use CleverAge\RestProcessBundle\Client\ClientInterface;
use CleverAge\RestProcessBundle\Client\UrlOrigin;
use CleverAge\RestProcessBundle\Exception\RestRequestException;
use CleverAge\RestProcessBundle\Exception\UnexpectedValueException;
use CleverAge\RestProcessBundle\Logger\SensitiveDataMasker;
use CleverAge\RestProcessBundle\Registry\ClientRegistry;
use Psr\Log\LoggerInterface;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\Options;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PropertyAccess\Exception\ExceptionInterface as PropertyAccessExceptionInterface;
use Symfony\Component\PropertyAccess\PropertyAccessorInterface;
use Symfony\Component\PropertyAccess\PropertyPath;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Reads a paginated collection of a REST API: sends the first request, outputs its raw body, then requests the next
 * page, and so on until the last one. One output per page; the pagination starts again for each input.
 *
 * @phpstan-type Pagination array{
 *      'type': 'page'|'offset'|'cursor'|'link',
 *      'parameter': string|null,
 *      'start': int|null,
 *      'limit_parameter': string|null,
 *      'limit': int|null,
 *      'items_path': string|null,
 *      'next_path': string|null,
 *      'max_pages': int|null,
 * }
 * @phpstan-type TaskOptions array{
 *      'client': string,
 *      'url': string,
 *      'method': 'GET'|'POST',
 *      'headers': array<mixed>,
 *      'url_parameters': array<mixed>,
 *      'data': array<mixed>|null,
 *      'sends': string,
 *      'expects': string,
 *      'valid_response_code': array<int>,
 *      'log_response': bool,
 *      'pagination': Pagination,
 * }
 * @phpstan-type PaginatedRequestOptions array{
 *      'url': string,
 *      'method': string,
 *      'headers': array<mixed>,
 *      'url_parameters': array<mixed>,
 *      'sends': string,
 *      'expects': string,
 *      'data': array<mixed>|null
 * }
 */
final class PaginatedRequestTask extends AbstractConfigurableTask implements IterableTaskInterface
{
    private const array INPUT_KEYS = ['url', 'method', 'headers', 'url_parameters', 'sends', 'expects', 'data'];

    /**
     * The request of the next page of the current input, null between two reads.
     *
     * @var PaginatedRequestOptions|null
     */
    private ?array $request = null;

    /** Number of the last page requested in the current read */
    private int $page = 0;

    /** Page number or offset of the current request */
    private ?int $value = null;

    /** @var array<string, true> cursors and links already requested in the current read */
    private array $seen = [];

    private ?string $previousHash = null;

    /** URL of the first request of the current read, for the logs */
    private string $readUrl = '';

    /**
     * Data of the first request of the current read: a "next" link in GET is merged with it.
     *
     * @var array<mixed>|null
     */
    private ?array $initialData = null;

    private bool $hasNextPage = false;

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly ClientRegistry $registry,
        private readonly PropertyAccessorInterface $propertyAccessor,
    ) {
    }

    public function initialize(ProcessState $state): void
    {
        parent::initialize($state);

        /** @var TaskOptions $options */
        $options = $this->getOptions($state);
        $this->assertJsonIsExpected($options['expects'], $options['pagination']);
    }

    /**
     * Sends the request of the current page. All the checks are done here, never in next(): the error strategy of the
     * task only applies to the exceptions thrown by execute().
     *
     * @throws \Throwable
     */
    public function execute(ProcessState $state): void
    {
        /** @var TaskOptions $options */
        $options = $this->getOptions($state);
        $this->request ??= $this->startRead($state, $options);
        $this->hasNextPage = false;
        $request = $this->request;
        $page = ++$this->page;

        $this->logger->debug(
            "Sending request {$request['method']} to '".SensitiveDataMasker::maskUrl($request['url'])."' (page {$page})",
            ['requestOptions' => $this->maskRequest($request), 'page' => $page]
        );

        $response = null;
        $content = null;
        try {
            $client = $this->registry->getClient($options['client']);
            $response = $client->call($request);
            $statusCode = $response->getStatusCode();
            $content = $response->getContent(false);
            if ($options['log_response']) {
                $this->logger->debug(
                    "Response received from '".SensitiveDataMasker::maskUrl($request['url'])."' (page {$page})",
                    [
                        'requestOptions' => $this->maskRequest($request),
                        'page' => $page,
                        'status_code' => $statusCode,
                        'headers' => $this->maskHeaders($response),
                        'content' => $content,
                    ]
                );
            }

            if (!\in_array($statusCode, $options['valid_response_code'], false)) {
                throw new RestRequestException('Invalid response code');
            }

            $this->handlePage($state, $client, $response, $content, $options);
        } catch (\Throwable $e) {
            // The body of the failing page goes to the error outputs; the next input starts a new read
            if (null !== $content) {
                $state->setErrorOutput($content);
            }
            $this->request = null;
            $this->hasNextPage = false;

            $this->logger->error(
                'REST request failed',
                [
                    'client' => $options['client'],
                    'options' => SensitiveDataMasker::mask($options),
                    'request_options' => $this->maskRequest($request),
                    'page' => $page,
                    // A transport error gives the URL, a next link of the API may hold a credential
                    'message' => SensitiveDataMasker::maskUrl($e->getMessage()),
                    ...($response instanceof ResponseInterface ? $this->getResponseDetails($response) : []),
                ]
            );
            $this->logger->warning(
                "Paginated read of '".SensitiveDataMasker::maskUrl($this->readUrl)."' stopped on page {$page} by an error: the read is incomplete",
                ['page' => $page]
            );

            throw $e;
        }
    }

    /**
     * Never throws: decides from the response already received by execute().
     */
    public function next(ProcessState $state): bool
    {
        if ($this->hasNextPage) {
            return true;
        }
        $this->request = null;

        return false;
    }

    public function reset(): void
    {
        parent::reset();
        $this->request = null;
        $this->hasNextPage = false;
    }

    protected function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired(['client', 'url', 'pagination']);
        $resolver->setDefaults(
            [
                'method' => 'GET',
                'headers' => [],
                'url_parameters' => [],
                'data' => null,
                'sends' => 'application/json',
                'expects' => 'application/json',
                'valid_response_code' => [200, 201, 204],
                'log_response' => false,
            ]
        );

        $resolver->setAllowedTypes('client', ['string']);
        $resolver->setAllowedTypes('url', ['string']);
        $resolver->setAllowedTypes('method', ['string']);
        $resolver->setAllowedValues('method', ['GET', 'POST']);
        $resolver->setAllowedTypes('headers', ['array']);
        $resolver->setAllowedTypes('url_parameters', ['array']);
        $resolver->setAllowedTypes('data', ['array', 'null']);
        $resolver->setAllowedTypes('sends', ['string']);
        $resolver->setAllowedTypes('expects', ['string']);
        $resolver->setAllowedTypes('valid_response_code', ['array']);
        $resolver->setAllowedTypes('log_response', ['bool']);
        $resolver->setOptions('pagination', static function (OptionsResolver $pagination): void {
            $pagination->setRequired('type');
            $pagination->setAllowedValues('type', ['page', 'offset', 'cursor', 'link']);
            $pagination->setDefaults(
                [
                    'parameter' => static fn (Options $options): ?string => match ($options['type']) {
                        'page' => 'page',
                        'offset' => 'offset',
                        'cursor' => 'cursor',
                        default => null,
                    },
                    'start' => static fn (Options $options): ?int => match ($options['type']) {
                        'page' => 1,
                        'offset' => 0,
                        default => null,
                    },
                    'limit_parameter' => null,
                    'limit' => null,
                    'items_path' => null,
                    'next_path' => null,
                    'max_pages' => null,
                ]
            );
            $pagination->setAllowedTypes('parameter', ['string', 'null']);
            $pagination->setAllowedTypes('start', ['int', 'null']);
            $pagination->setAllowedTypes('limit_parameter', ['string', 'null']);
            $pagination->setAllowedTypes('limit', ['int', 'null']);
            $pagination->setAllowedValues('limit', static fn (?int $value): bool => null === $value || $value > 0);
            $pagination->setAllowedTypes('items_path', ['string', 'null']);
            $pagination->setAllowedTypes('next_path', ['string', 'null']);
            $pagination->setAllowedTypes('max_pages', ['int', 'null']);
            $pagination->setAllowedValues('max_pages', static fn (?int $value): bool => null === $value || $value > 0);

            $pagination->setNormalizer('parameter', static function (Options $options, ?string $value): ?string {
                self::assertUsedByType($options, 'parameter', $value, ['page', 'offset', 'cursor']);

                return $value;
            });
            $pagination->setNormalizer('start', static function (Options $options, ?int $value): ?int {
                self::assertUsedByType($options, 'start', $value, ['page', 'offset']);

                return $value;
            });
            $pagination->setNormalizer('limit', static function (Options $options, ?int $value): ?int {
                if (null === $value && 'offset' === $options['type']) {
                    throw new InvalidOptionsException('The option "pagination[limit]" is required by the type "offset": it is the increment of the offset.');
                }
                self::assertUsedByType($options, 'limit', $value, ['page', 'offset'], false);

                return $value;
            });
            $pagination->setNormalizer('limit_parameter', static function (Options $options, ?string $value): ?string {
                // Without it, the API uses its own page size: an offset increased by limit would skip items
                if (null === $value && 'offset' === $options['type']) {
                    throw new InvalidOptionsException('The option "pagination[limit_parameter]" is required by the type "offset": without it, the API uses its own page size and the offset, increased by "limit", would skip items.');
                }
                self::assertUsedByType($options, 'limit_parameter', $value, ['page', 'offset'], false);
                if (null !== $value && null === $options['limit']) {
                    throw new InvalidOptionsException('The option "pagination[limit_parameter]" requires "pagination[limit]", the page size it sends.');
                }

                return $value;
            });
            $pagination->setNormalizer('items_path', static function (Options $options, ?string $value): ?string {
                self::assertUsedByType($options, 'items_path', $value, ['page', 'offset'], false);

                return self::normalizePropertyPath('items_path', $value);
            });
            $pagination->setNormalizer('next_path', static function (Options $options, ?string $value): ?string {
                if (null === $value && 'cursor' === $options['type']) {
                    throw new InvalidOptionsException('The option "pagination[next_path]" is required by the type "cursor".');
                }
                if (null !== $value && \in_array($options['type'], ['page', 'offset'], true)) {
                    throw new InvalidOptionsException(\sprintf('The option "pagination[next_path]" is not used by the type "%s".', $options['type']));
                }

                return self::normalizePropertyPath('next_path', $value);
            });
        });
    }

    /**
     * The URL of a next page is given by the API: it may hold a credential in its query string.
     *
     * @param PaginatedRequestOptions $request
     *
     * @return array<mixed>
     */
    private function maskRequest(array $request): array
    {
        return ['url' => SensitiveDataMasker::maskUrl($request['url'])] + SensitiveDataMasker::mask($request);
    }

    /**
     * The "Link" header holds the URLs of the next pages.
     *
     * @return array<mixed>
     */
    private function maskHeaders(ResponseInterface $response): array
    {
        $headers = SensitiveDataMasker::mask($response->getHeaders(false));
        if (isset($headers['link']) && \is_array($headers['link'])) {
            $headers['link'] = array_map(static fn (mixed $link): mixed => \is_string($link) ? SensitiveDataMasker::maskUrl($link) : $link, $headers['link']);
        }

        return $headers;
    }

    /**
     * A key of "pagination" is required by the types that use it (when $required), and rejected for the others.
     *
     * @param Options<array<string, mixed>> $options
     * @param list<string>                  $types
     */
    private static function assertUsedByType(Options $options, string $key, mixed $value, array $types, bool $required = true): void
    {
        $type = $options['type'];
        \assert(\is_string($type));
        if (null === $value && $required && \in_array($type, $types, true)) {
            throw new InvalidOptionsException(\sprintf('The option "pagination[%s]" is required by the type "%s".', $key, $type));
        }
        if (null !== $value && !\in_array($type, $types, true)) {
            throw new InvalidOptionsException(\sprintf('The option "pagination[%s]" is not used by the type "%s".', $key, $type));
        }
    }

    private static function normalizePropertyPath(string $option, ?string $value): ?string
    {
        if (null === $value) {
            return null;
        }
        try {
            new PropertyPath($value);
        } catch (PropertyAccessExceptionInterface $e) {
            throw new InvalidOptionsException(\sprintf('The option "pagination[%s]" is not a valid property path: %s', $option, $e->getMessage()), 0, $e);
        }

        return $value;
    }

    /**
     * The request of the first page, from the options overridden by the input.
     *
     * @param TaskOptions $options
     *
     * @return PaginatedRequestOptions
     */
    private function startRead(ProcessState $state, array $options): array
    {
        $input = $state->getInput() ?: [];
        if (!\is_array($input)) {
            throw new UnexpectedValueException(\sprintf('PaginatedRequestTask expects an array or empty input, %s given', get_debug_type($input)));
        }
        foreach (array_keys($input) as $key) {
            if ('pagination' === $key) {
                throw new UnexpectedValueException('The "pagination" option of PaginatedRequestTask cannot be overridden by the input');
            }
            if (!\in_array($key, self::INPUT_KEYS, true)) {
                throw new UnexpectedValueException(\sprintf('Unknown input key "%s" of PaginatedRequestTask, expected one of "%s"', $key, implode('", "', self::INPUT_KEYS)));
            }
        }

        $request = array_merge(
            [
                'url' => $options['url'],
                'method' => $options['method'],
                'headers' => $options['headers'],
                'url_parameters' => $options['url_parameters'],
                'sends' => $options['sends'],
                'expects' => $options['expects'],
                'data' => $options['data'],
            ],
            $input
        );
        if (!\in_array($request['method'], ['GET', 'POST'], true)) {
            throw new UnexpectedValueException(\sprintf('PaginatedRequestTask sends GET or POST requests, %s given', \is_string($request['method']) ? $request['method'] : get_debug_type($request['method'])));
        }
        if (null !== $request['data'] && !\is_array($request['data'])) {
            throw new UnexpectedValueException(\sprintf('The data of PaginatedRequestTask must be an array or null, %s given', get_debug_type($request['data'])));
        }
        foreach (['url', 'sends', 'expects'] as $key) {
            if (!\is_string($request[$key])) {
                throw new UnexpectedValueException(\sprintf('The "%s" input key of PaginatedRequestTask must be a string, %s given', $key, get_debug_type($request[$key])));
            }
        }
        foreach (['headers', 'url_parameters'] as $key) {
            if (!\is_array($request[$key])) {
                throw new UnexpectedValueException(\sprintf('The "%s" input key of PaginatedRequestTask must be an array, %s given', $key, get_debug_type($request[$key])));
            }
        }
        /** @var PaginatedRequestOptions $request */
        $pagination = $options['pagination'];
        $this->assertJsonIsExpected($request['expects'], $pagination);

        $value = null;
        if (\in_array($pagination['type'], ['page', 'offset'], true)) {
            $value = (int) $pagination['start'];
            $request['data'] = $this->withPageParameters($request['data'], $pagination, $value);
        }

        $this->page = 0;
        $this->value = $value;
        $this->seen = [];
        $this->previousHash = null;
        $this->readUrl = $request['url'];
        $this->initialData = $request['data'];

        return $request;
    }

    /**
     * Outputs the page, or skips it when it is empty, and prepares the request of the next page, if any.
     *
     * @param TaskOptions $options
     *
     * @throws RestRequestException
     */
    private function handlePage(ProcessState $state, ClientInterface $client, ResponseInterface $response, string $content, array $options): void
    {
        $pagination = $options['pagination'];

        // An empty body (e.g. "204 No Content") ends the pagination
        if ('' === trim($content)) {
            $state->setSkipped(true);

            return;
        }

        if (\in_array($pagination['type'], ['cursor', 'link'], true) && $this->isMaxPagesReached($pagination)) {
            // No next request: its cursor or link is not checked, the page is output
            $state->setOutput($content);
            if ($this->announcesNextPage($response, $content, $pagination)) {
                $this->warnMaxPagesReached($pagination);
            }

            return;
        }

        $next = match ($pagination['type']) {
            'page', 'offset' => $this->getNextPageRequest($content, $pagination),
            'cursor' => $this->getNextCursorRequest($content, $pagination),
            'link' => $this->getNextLinkRequest($client, $response, $content, $pagination),
        };

        if (false === $next) {
            // Empty page: never output, ends the pagination
            $state->setSkipped(true);

            return;
        }

        $state->setOutput($content);
        if (null === $next) {
            return;
        }

        if ($this->isMaxPagesReached($pagination)) {
            $this->warnMaxPagesReached($pagination);

            return;
        }

        $this->request = $next;
        $this->hasNextPage = true;
    }

    /**
     * @param Pagination $pagination
     */
    private function isMaxPagesReached(array $pagination): bool
    {
        return null !== $pagination['max_pages'] && $this->page >= $pagination['max_pages'];
    }

    /**
     * @param Pagination $pagination
     */
    private function warnMaxPagesReached(array $pagination): void
    {
        $this->logger->warning(
            "Paginated read of '".SensitiveDataMasker::maskUrl($this->readUrl)."' stopped by max_pages ({$pagination['max_pages']}): the next pages are not read",
            ['page' => $this->page]
        );
    }

    /**
     * Whether the page gives a next cursor or link, without checking it: it is not requested.
     *
     * @param Pagination $pagination
     */
    private function announcesNextPage(ResponseInterface $response, string $content, array $pagination): bool
    {
        if ('link' === $pagination['type'] && null === $pagination['next_path']) {
            return null !== $this->getNextLinkHeader($response);
        }
        $next = $this->readPath($this->decode($content), $pagination['next_path']);

        return null !== $next && '' !== $next;
    }

    /**
     * @param Pagination $pagination
     *
     * @return PaginatedRequestOptions|false|null the next request, false for an empty page, null for the last page
     */
    private function getNextPageRequest(string $content, array $pagination): array|false|null
    {
        $items = $this->readPath($this->decode($content), $pagination['items_path']);
        if (null === $items || [] === $items) {
            return false;
        }
        if (!\is_array($items) || !array_is_list($items)) {
            throw new RestRequestException(\sprintf('The value at items_path "%s" is not a list of items, %s given', $pagination['items_path'] ?? '', get_debug_type($items)));
        }

        // An API ignoring the page parameter returns the same page again and again
        $hash = hash('xxh128', $content);
        if ($hash === $this->previousHash) {
            throw new RestRequestException(\sprintf('Pagination loop: page %d has the same body as the previous one', $this->page));
        }
        $this->previousHash = $hash;

        if (null !== $pagination['limit_parameter'] && null !== $pagination['limit'] && \count($items) < $pagination['limit']) {
            return null;
        }

        $value = (int) $this->value + ('offset' === $pagination['type'] ? (int) $pagination['limit'] : 1);
        $this->value = $value;
        $request = $this->request;
        \assert(null !== $request);
        $request['data'] = $this->withPageParameters($request['data'], $pagination, $value);

        return $request;
    }

    /**
     * @param Pagination $pagination
     *
     * @return PaginatedRequestOptions|null
     */
    private function getNextCursorRequest(string $content, array $pagination): ?array
    {
        $cursor = $this->readNext($content, $pagination);
        if (null === $cursor) {
            return null;
        }
        $this->markAsSeen($cursor, 'cursor');

        $request = $this->request;
        \assert(null !== $request);
        $request['data'] = [...$request['data'] ?? [], (string) $pagination['parameter'] => $cursor];

        return $request;
    }

    /**
     * @param Pagination $pagination
     *
     * @return PaginatedRequestOptions|null
     */
    private function getNextLinkRequest(ClientInterface $client, ResponseInterface $response, string $content, array $pagination): ?array
    {
        $currentUrl = $response->getInfo('url');
        $currentUrl = \is_string($currentUrl) ? $currentUrl : $client->getUri();
        // The URL of the first request: a "next" link pointing to it is a loop
        $this->seen['link:'.$currentUrl] = true;

        $link = null === $pagination['next_path'] ? $this->getNextLinkHeader($response) : $this->readNext($content, $pagination);
        if (null === $link) {
            return null;
        }
        $url = UrlOrigin::resolve($currentUrl, (string) $link);
        if (!UrlOrigin::isUnderBaseUri($client->getUri(), $url)) {
            throw new RestRequestException(\sprintf('The next link "%s" is not under the base URI "%s" of the client "%s"', SensitiveDataMasker::maskUrl($url), $client->getUri(), $client->getCode()));
        }
        $this->markAsSeen($url, 'link');

        $request = $this->request;
        \assert(null !== $request);
        $request['url'] = $url;
        // The URL is given by the API: no placeholder to replace
        $request['url_parameters'] = [];
        if ('GET' === $request['method'] && null !== $this->initialData) {
            // The query string of the link wins over the data of the first request, merged by the HTTP client
            $request['data'] = array_diff_key($this->initialData, array_flip($this->getQueryKeys($url)));
        }

        return $request;
    }

    /**
     * The cursor or link read at next_path: null, '' or missing ends the pagination.
     *
     * @param Pagination $pagination
     */
    private function readNext(string $content, array $pagination): int|string|null
    {
        $next = $this->readPath($this->decode($content), $pagination['next_path']);
        if (null === $next || '' === $next) {
            return null;
        }
        if (!\is_string($next) && !\is_int($next)) {
            throw new RestRequestException(\sprintf('The value at next_path "%s" must be a string or an integer, %s given', $pagination['next_path'] ?? '', get_debug_type($next)));
        }

        return $next;
    }

    private function markAsSeen(int|string $value, string $kind): void
    {
        $key = $kind.':'.$value;
        if (isset($this->seen[$key])) {
            // A cursor is opaque and may be sensitive: not given in the message
            throw new RestRequestException('link' === $kind ? \sprintf('Pagination loop: the next link "%s" was already requested', SensitiveDataMasker::maskUrl((string) $value)) : \sprintf('Pagination loop: the next cursor of page %d was already requested', $this->page));
        }
        $this->seen[$key] = true;
    }

    /**
     * The target of the first link of the "Link" response headers whose relation types include "next" (RFC 8288).
     */
    private function getNextLinkHeader(ResponseInterface $response): ?string
    {
        foreach ($response->getHeaders(false)['link'] ?? [] as $header) {
            // Link parameters, whose quoted values may hold "," and ";" (e.g. title="Books, page 2")
            // Possessive quantifiers: a long parameter value must not exhaust the PCRE stack
            if (false === preg_match_all('/<([^>]*+)>((?:\s*+;\s*+[^;,="\s]++(?:\s*+=\s*+(?:"(?:[^"\\\\]++|\\\\.)*+"|[^;,"\s]*+))?)*+)/', $header, $links, \PREG_SET_ORDER)) {
                // Never read as "no next link": the pagination would end silently
                throw new RestRequestException('Cannot parse the Link header of the response: '.preg_last_error_msg());
            }
            foreach ($links as $link) {
                // The parameters one by one: a "rel=" inside a quoted value is not a relation type
                preg_match_all('/;\s*+([^;,="\s]++)(?:\s*+=\s*+(?:"((?:[^"\\\\]++|\\\\.)*+)"|([^;,"\s]*+)))?/', $link[2], $parameters, \PREG_SET_ORDER | \PREG_UNMATCHED_AS_NULL);
                foreach ($parameters as $parameter) {
                    if ('rel' !== strtolower((string) $parameter[1])) {
                        continue;
                    }
                    $relationTypes = preg_split('/\s+/', strtolower(trim($parameter[2] ?? $parameter[3] ?? '')));
                    if (\is_array($relationTypes) && \in_array('next', $relationTypes, true)) {
                        return $link[1];
                    }

                    // Only the first "rel" parameter of a link is used (RFC 8288)
                    break;
                }
            }
        }

        return null;
    }

    /**
     * Names of the query parameters of a URL ("a[b]=1" gives "a").
     *
     * @return list<string>
     */
    private function getQueryKeys(string $url): array
    {
        $query = parse_url($url, \PHP_URL_QUERY);
        if (!\is_string($query) || '' === $query) {
            return [];
        }

        $keys = [];
        foreach (explode('&', $query) as $pair) {
            $name = urldecode(explode('=', $pair, 2)[0]);
            $keys[] = (string) preg_replace('/\[.*$/', '', $name);
        }

        return $keys;
    }

    /**
     * @param array<mixed>|null $data
     * @param Pagination        $pagination
     *
     * @return array<mixed>
     */
    private function withPageParameters(?array $data, array $pagination, int $value): array
    {
        $data ??= [];
        $data[(string) $pagination['parameter']] = $value;
        if (null !== $pagination['limit_parameter'] && null !== $pagination['limit']) {
            $data[$pagination['limit_parameter']] = $pagination['limit'];
        }

        return $data;
    }

    private function decode(string $content): mixed
    {
        try {
            return json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RestRequestException('The response body is not valid JSON: '.$e->getMessage(), 0, $e);
        }
    }

    private function readPath(mixed $decoded, ?string $path): mixed
    {
        if (null === $path) {
            return $decoded;
        }
        if (!\is_array($decoded) && !\is_object($decoded)) {
            throw new RestRequestException(\sprintf('Cannot read "%s" in the response body: %s given', $path, get_debug_type($decoded)));
        }

        try {
            return $this->propertyAccessor->getValue($decoded, $path);
        } catch (PropertyAccessExceptionInterface $e) {
            throw new RestRequestException(\sprintf('Cannot read "%s" in the response body: %s', $path, $e->getMessage()), 0, $e);
        }
    }

    /**
     * @param Pagination $pagination
     */
    private function assertJsonIsExpected(string $expects, array $pagination): void
    {
        $decodesBody = \in_array($pagination['type'], ['page', 'offset', 'cursor'], true) || null !== $pagination['next_path'];
        if ($decodesBody && !preg_match('#[/+]json\b#i', $expects)) {
            throw new UnexpectedValueException(\sprintf('The pagination type "%s" reads the response body as JSON: "expects" must be a JSON media type, "%s" given', $pagination['type'], $expects));
        }
    }

    /**
     * Headers and body of the response, for the error log: not available after a transport error.
     *
     * @return array{raw_headers?: array<mixed>, raw_body?: string}
     */
    private function getResponseDetails(ResponseInterface $response): array
    {
        try {
            return [
                'raw_headers' => $this->maskHeaders($response),
                'raw_body' => $response->getContent(false),
            ];
        } catch (TransportExceptionInterface) {
            return [];
        }
    }
}
