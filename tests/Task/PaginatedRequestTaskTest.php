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

namespace CleverAge\RestProcessBundle\Tests\Task;

use CleverAge\ProcessBundle\Configuration\ProcessConfiguration;
use CleverAge\ProcessBundle\Configuration\TaskConfiguration;
use CleverAge\ProcessBundle\Context\ContextualOptionResolver;
use CleverAge\ProcessBundle\Model\ProcessHistory;
use CleverAge\ProcessBundle\Model\ProcessState;
use CleverAge\RestProcessBundle\Client\Client;
use CleverAge\RestProcessBundle\Client\UrlOrigin;
use CleverAge\RestProcessBundle\Exception\RestRequestException;
use CleverAge\RestProcessBundle\Exception\UnexpectedValueException;
use CleverAge\RestProcessBundle\Logger\SensitiveDataMasker;
use CleverAge\RestProcessBundle\Registry\ClientRegistry;
use CleverAge\RestProcessBundle\Task\PaginatedRequestTask;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\OptionsResolver\Exception\InvalidOptionsException;
use Symfony\Component\OptionsResolver\Exception\MissingOptionsException;
use Symfony\Component\PropertyAccess\PropertyAccess;

#[CoversClass(PaginatedRequestTask::class)]
#[UsesClass(Client::class)]
#[UsesClass(ClientRegistry::class)]
#[UsesClass(SensitiveDataMasker::class)]
#[UsesClass(UrlOrigin::class)]
class PaginatedRequestTaskTest extends TestCase
{
    private const string BASE_URI = 'https://example.com/api';

    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    private array $logs = [];

    /** @var list<array{method: string, url: string, body: string}> */
    private array $requests = [];

    /** @var list<MockResponse> */
    private array $responses = [];

    public function testPageInGetStopsOnAShortPage(): void
    {
        [$task, $state] = $this->createTask(
            ['data' => ['status' => 'published'], 'pagination' => ['type' => 'page', 'limit_parameter' => 'per_page', 'limit' => 2, 'items_path' => '[data]']],
            [$this->json(['data' => [1, 2]]), $this->json(['data' => [3, 4]]), $this->json(['data' => [5]])]
        );

        self::assertSame(['{"data":[1,2]}', '{"data":[3,4]}', '{"data":[5]}'], $this->read($task, $state));
        self::assertSame(
            [
                'https://example.com/api/books?status=published&page=1&per_page=2',
                'https://example.com/api/books?status=published&page=2&per_page=2',
                'https://example.com/api/books?status=published&page=3&per_page=2',
            ],
            array_column($this->requests, 'url')
        );
    }

    public function testPageWithoutLimitParameterStopsOnAnEmptyPageNotOutput(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'page', 'start' => 0, 'limit' => 2, 'items_path' => '[data]']],
            [$this->json(['data' => [1, 2]]), $this->json(['data' => [3]]), $this->json(['data' => []])]
        );

        // A page shorter than limit does not end the read without limit_parameter: the API may use another size
        self::assertSame(['{"data":[1,2]}', '{"data":[3]}'], $this->read($task, $state));
        self::assertSame(
            ['https://example.com/api/books?page=0', 'https://example.com/api/books?page=1', 'https://example.com/api/books?page=2'],
            array_column($this->requests, 'url')
        );
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function provideLastPages(): iterable
    {
        yield 'empty list' => [['data' => []]];
        yield 'null' => [['data' => null]];
        yield 'missing' => [['meta' => []]];
    }

    /**
     * @param array<mixed> $lastPage
     */
    #[DataProvider('provideLastPages')]
    public function testItemsPathEndingThePagination(array $lastPage): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'page', 'items_path' => '[data]']],
            [$this->json(['data' => [1]]), $this->json($lastPage)]
        );

        self::assertSame(['{"data":[1]}'], $this->read($task, $state));
        self::assertCount(2, $this->requests);
    }

    public function testItemsAtTheRootOfTheBody(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'page']],
            [$this->json([1, 2]), $this->json([])]
        );

        self::assertSame(['[1,2]'], $this->read($task, $state));
    }

    public function testFirstEmptyPageIsNotOutput(): void
    {
        [$task, $state] = $this->createTask(['pagination' => ['type' => 'page']], [$this->json([])]);

        $task->execute($state);

        self::assertTrue($state->isSkipped());
        self::assertFalse($task->next($state));
    }

    public function testOffsetInPost(): void
    {
        [$task, $state] = $this->createTask(
            [
                'method' => 'POST',
                'data' => ['query' => ['author' => 'Hugo']],
                'pagination' => ['type' => 'offset', 'limit_parameter' => 'size', 'limit' => 2, 'items_path' => '[data]'],
            ],
            [$this->json(['data' => [1, 2]]), $this->json(['data' => [3]])]
        );

        self::assertCount(2, $this->read($task, $state));
        self::assertSame(['POST', 'POST'], array_column($this->requests, 'method'));
        self::assertSame(
            ['{"query":{"author":"Hugo"},"offset":0,"size":2}', '{"query":{"author":"Hugo"},"offset":2,"size":2}'],
            array_column($this->requests, 'body')
        );
    }

    public function testOffsetInGet(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'offset', 'parameter' => 'skip', 'limit_parameter' => 'take', 'limit' => 1]],
            [$this->json([1]), $this->json([2]), $this->json([])]
        );

        self::assertSame(['[1]', '[2]'], $this->read($task, $state));
        self::assertSame(
            ['https://example.com/api/books?skip=0&take=1', 'https://example.com/api/books?skip=1&take=1', 'https://example.com/api/books?skip=2&take=1'],
            array_column($this->requests, 'url')
        );
    }

    public function testCursorInGet(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'cursor', 'next_path' => '[meta][next_cursor]']],
            [$this->json(['meta' => ['next_cursor' => 'abc']]), $this->json(['meta' => ['next_cursor' => 42]]), $this->json(['meta' => ['next_cursor' => null]])]
        );

        self::assertCount(3, $this->read($task, $state));
        self::assertSame(
            ['https://example.com/api/books', 'https://example.com/api/books?cursor=abc', 'https://example.com/api/books?cursor=42'],
            array_column($this->requests, 'url')
        );
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function provideLastCursors(): iterable
    {
        yield 'null' => [['meta' => ['next_cursor' => null]]];
        yield 'empty string' => [['meta' => ['next_cursor' => '']]];
        yield 'missing' => [['meta' => []]];
    }

    /**
     * @param array<mixed> $lastPage
     */
    #[DataProvider('provideLastCursors')]
    public function testCursorInPostEndsWithoutNextCursor(array $lastPage): void
    {
        [$task, $state] = $this->createTask(
            ['method' => 'POST', 'data' => ['query' => ['author' => 'Hugo']], 'pagination' => ['type' => 'cursor', 'next_path' => '[meta][next_cursor]']],
            [$this->json(['meta' => ['next_cursor' => 'abc']]), $this->json($lastPage)]
        );

        self::assertCount(2, $this->read($task, $state));
        self::assertSame(['{"query":{"author":"Hugo"}}', '{"query":{"author":"Hugo"},"cursor":"abc"}'], array_column($this->requests, 'body'));
    }

    public function testLinkHeaderInGet(): void
    {
        [$task, $state] = $this->createTask(
            ['url' => '/books/{shelf}', 'url_parameters' => ['shelf' => 'a'], 'data' => ['api_key' => 'KEY', 'page' => 1], 'pagination' => ['type' => 'link']],
            [
                new MockResponse('[1]', ['response_headers' => ['Link: <https://example.com/api/books/a?page=2>; rel="next", <https://example.com/api/books/a?page=9>; rel="last"']]),
                // Relative reference, several relation types, unquoted
                new MockResponse('[2]', ['response_headers' => ['Link: <?page=3>; rel=next']]),
                new MockResponse('[3]', ['response_headers' => ['Link: </api/books/a?page=1>; rel="prev first"']]),
            ]
        );

        self::assertSame(['[1]', '[2]', '[3]'], $this->read($task, $state));
        // The query string of the link wins over data, the other keys of data are kept
        self::assertSame(
            [
                'https://example.com/api/books/a?api_key=KEY&page=1',
                'https://example.com/api/books/a?page=2&api_key=KEY',
                'https://example.com/api/books/a?page=3&api_key=KEY',
            ],
            array_column($this->requests, 'url')
        );
    }

    public function testLinkInGetIsMergedWithTheDataOfTheFirstRequest(): void
    {
        [$task, $state] = $this->createTask(
            ['data' => ['api_key' => 'KEY', 'q' => 'a'], 'pagination' => ['type' => 'link', 'next_path' => '[next]']],
            [$this->json(['next' => '/api/books?page=2&q=b']), $this->json(['next' => '/api/books?page=3']), $this->json([])]
        );

        $this->read($task, $state);

        // A key given by a link wins on this page only: the next page starts again from the data of the first request
        self::assertSame(
            [
                'https://example.com/api/books?api_key=KEY&q=a',
                'https://example.com/api/books?page=2&q=b&api_key=KEY',
                'https://example.com/api/books?page=3&api_key=KEY&q=a',
            ],
            array_column($this->requests, 'url')
        );
    }

    public function testLinkHeaderWithQuotedParameters(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'link']],
            [
                new MockResponse('[1]', ['response_headers' => ['Link: </api/books?page=1>; title="Books, page 1; first"; rel="prev", </api/books?page=2>; title="Books, page 2"; rel="next"']]),
                new MockResponse('[2]'),
            ]
        );

        self::assertCount(2, $this->read($task, $state));
        self::assertSame('https://example.com/api/books?page=2', $this->requests[1]['url']);
    }

    public function testRelInsideAQuotedValueIsNotARelationType(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'link']],
            [new MockResponse('[1]', ['response_headers' => ['Link: </api/books?page=0>; title="first; rel=next"; rel="prev"']])]
        );

        self::assertSame(['[1]'], $this->read($task, $state));
        self::assertCount(1, $this->requests);
    }

    /**
     * @return iterable<string, array{array<mixed>, list<MockResponse>, list<string>}>
     */
    public static function provideNextNotCheckedOnTheLastPage(): iterable
    {
        yield 'link to another host' => [
            ['type' => 'link', 'next_path' => '[next]', 'max_pages' => 1],
            [new MockResponse('{"next":"https://other.example.com/api/books"}')],
            ["Paginated read of '/books' stopped by max_pages (1): the next pages are not read"],
        ];
        yield 'cursor seen before' => [
            ['type' => 'cursor', 'next_path' => '[next]', 'max_pages' => 2],
            [new MockResponse('{"next":"A"}'), new MockResponse('{"next":"A"}')],
            ["Paginated read of '/books' stopped by max_pages (2): the next pages are not read"],
        ];
        yield 'link header' => [
            ['type' => 'link', 'max_pages' => 1],
            [new MockResponse('[1]', ['response_headers' => ['Link: <https://evil.com/x>; rel="next"']])],
            ["Paginated read of '/books' stopped by max_pages (1): the next pages are not read"],
        ];
        yield 'no next link' => [['type' => 'link', 'max_pages' => 1], [new MockResponse('[1]')], []];
    }

    /**
     * @param array<mixed>       $pagination
     * @param list<MockResponse> $responses
     * @param list<string>       $warnings
     */
    #[DataProvider('provideNextNotCheckedOnTheLastPage')]
    public function testNextIsNotCheckedOnTheLastPageAllowedByMaxPages(array $pagination, array $responses, array $warnings): void
    {
        [$task, $state] = $this->createTask(['pagination' => $pagination], $responses);

        self::assertCount(\count($responses), $this->read($task, $state));
        self::assertSame($warnings, $this->getMessages('warning'));
    }

    public function testLinkHeaderWithALongParameter(): void
    {
        $title = str_repeat('x', 100000);
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'link']],
            [new MockResponse('[1]', ['response_headers' => ["Link: </api/books?page=2>; title=\"{$title}\"; rel=\"next\""]]), new MockResponse('[2]')]
        );

        self::assertCount(2, $this->read($task, $state));
    }

    public function testLinkHeaderInPostSendsTheBodyAgain(): void
    {
        [$task, $state] = $this->createTask(
            ['method' => 'POST', 'data' => ['query' => 'hugo'], 'pagination' => ['type' => 'link']],
            [
                new MockResponse('[1]', ['response_headers' => ['Link: <https://example.com/api/books?page=2>; rel="next"']]),
                new MockResponse('[2]'),
            ]
        );

        self::assertCount(2, $this->read($task, $state));
        self::assertSame(['POST', 'POST'], array_column($this->requests, 'method'));
        self::assertSame(['https://example.com/api/books', 'https://example.com/api/books?page=2'], array_column($this->requests, 'url'));
        self::assertSame(['{"query":"hugo"}', '{"query":"hugo"}'], array_column($this->requests, 'body'));
    }

    public function testLinkInTheBody(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'link', 'next_path' => '[next]']],
            [$this->json(['next' => 'https://example.com/api/books?page=2']), $this->json(['next' => '/api/books?page=3']), $this->json(['next' => null])]
        );

        self::assertCount(3, $this->read($task, $state));
        self::assertSame(
            ['https://example.com/api/books', 'https://example.com/api/books?page=2', 'https://example.com/api/books?page=3'],
            array_column($this->requests, 'url')
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideForeignLinks(): iterable
    {
        yield 'user info' => ['https://example.com@evil.com/api/books?page=2'];
        yield 'sub-domain of another host' => ['https://example.com.evil.com/api/books?page=2'];
        yield 'other host' => ['https://evil.com/api/books?page=2'];
        yield 'path sharing the prefix of the base path' => ['https://example.com/api-other/books'];
        yield 'path outside the base path' => ['https://example.com/admin'];
        yield 'dot segment' => ['https://example.com/api/../admin'];
        yield 'relative dot segment' => ['../admin'];
        yield 'other scheme' => ['http://example.com/api/books?page=2'];
        yield 'other port' => ['https://example.com:8443/api/books?page=2'];
        yield 'network-path reference' => ['//evil.com/api/books'];
    }

    #[DataProvider('provideForeignLinks')]
    public function testLinkOutsideTheBaseUriIsRejected(string $link): void
    {
        [$task, $state] = $this->createTask(
            ['headers' => ['Authorization' => 'Bearer SECRET'], 'pagination' => ['type' => 'link']],
            [new MockResponse('[1]', ['response_headers' => ["Link: <{$link}>; rel=\"next\""]])],
            TaskConfiguration::STRATEGY_SKIP
        );

        try {
            $task->execute($state);
            self::fail('The task must fail');
        } catch (RestRequestException $e) {
            self::assertStringContainsString('is not under the base URI "https://example.com/api"', $e->getMessage());
        }

        // No request sent with the headers of the client to the link
        self::assertCount(1, $this->requests);
        self::assertSame('[1]', $state->getErrorOutput());
        self::assertFalse($task->next($state));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLinksUnderTheBaseUri(): iterable
    {
        yield 'upper-case scheme and host' => ['HTTPS://EXAMPLE.COM/api/books?page=2'];
        yield 'explicit default port' => ['https://example.com:443/api/books?page=2'];
    }

    #[DataProvider('provideLinksUnderTheBaseUri')]
    public function testLinkUnderTheBaseUriIsAccepted(string $link): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'link']],
            [new MockResponse('[1]', ['response_headers' => ["Link: <{$link}>; rel=\"next\""]]), new MockResponse('[2]')]
        );

        self::assertCount(2, $this->read($task, $state));
    }

    public function testMaxPages(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'page', 'max_pages' => 2]],
            [$this->json([1]), $this->json([2]), $this->json([3])]
        );

        self::assertSame(['[1]', '[2]'], $this->read($task, $state));
        self::assertCount(2, $this->requests);
        self::assertSame(["Paginated read of '/books' stopped by max_pages (2): the next pages are not read"], $this->getMessages('warning'));
    }

    public function testWarningsGiveTheUrlOfTheInput(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'page', 'max_pages' => 1]],
            [$this->json([1]), new MockResponse('', ['http_code' => 500])]
        );
        $state->setInput(['url' => '/authors']);
        $this->read($task, $state);

        $state->setInput(['url' => '/publishers']);
        try {
            $this->read($task, $state);
            self::fail('The task must fail');
        } catch (RestRequestException) {
        }

        self::assertSame(
            [
                "Paginated read of '/authors' stopped by max_pages (1): the next pages are not read",
                "Paginated read of '/publishers' stopped on page 1 by an error: the read is incomplete",
            ],
            $this->getMessages('warning')
        );
    }

    public function testContextualValuesInPagination(): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'page', 'max_pages' => '{{ max }}', 'parameter' => '{{ parameter }}']],
            [$this->json([1]), $this->json([2])],
            context: ['max' => 1, 'parameter' => 'p']
        );

        self::assertSame(['[1]'], $this->read($task, $state));
        self::assertSame(['https://example.com/api/books?p=1'], array_column($this->requests, 'url'));
    }

    /**
     * @return iterable<string, array{array<mixed>, list<MockResponse>, string}>
     */
    public static function provideLoops(): iterable
    {
        $cursor = static fn (string $cursor): MockResponse => new MockResponse(json_encode(['next' => $cursor], \JSON_THROW_ON_ERROR));
        $link = static fn (string $url): MockResponse => new MockResponse('[1]', ['response_headers' => ["Link: <{$url}>; rel=\"next\""]]);

        yield 'same cursor twice in a row' => [['type' => 'cursor', 'next_path' => '[next]'], [$cursor('A'), $cursor('A')], 'Pagination loop: the next cursor of page 2 was already requested'];
        yield 'cursor seen before' => [['type' => 'cursor', 'next_path' => '[next]'], [$cursor('A'), $cursor('B'), $cursor('A')], 'Pagination loop: the next cursor of page 3 was already requested'];
        yield 'link to the current URL' => [['type' => 'link'], [$link('https://example.com/api/books')], 'already requested'];
        yield 'link seen before' => [['type' => 'link'], [$link('/api/books?page=2'), $link('/api/books?page=3'), $link('/api/books?page=2')], 'already requested'];
        yield 'page API ignoring the page parameter' => [['type' => 'page'], [new MockResponse('[1]'), new MockResponse('[1]')], 'page 2 has the same body as the previous one'];
    }

    /**
     * @param array<mixed>       $pagination
     * @param list<MockResponse> $responses
     */
    #[DataProvider('provideLoops')]
    public function testLoopGuard(array $pagination, array $responses, string $message): void
    {
        [$task, $state] = $this->createTask(['pagination' => $pagination], $responses);

        $this->expectException(RestRequestException::class);
        $this->expectExceptionMessage($message);
        $this->read($task, $state);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideErrorStrategies(): iterable
    {
        yield 'skip' => [TaskConfiguration::STRATEGY_SKIP];
        yield 'stop' => [TaskConfiguration::STRATEGY_STOP];
    }

    #[DataProvider('provideErrorStrategies')]
    public function testInvalidResponseCodeOnPage2(string $errorStrategy): void
    {
        [$task, $state] = $this->createTask(
            ['pagination' => ['type' => 'page']],
            [$this->json([1]), new MockResponse('{"error":"unavailable"}', ['http_code' => 503]), $this->json([1]), $this->json([])],
            $errorStrategy
        );

        $task->execute($state);
        self::assertSame('[1]', $state->getOutput());
        self::assertTrue($task->next($state));

        try {
            $task->execute($state);
            self::fail('The task must fail');
        } catch (RestRequestException $e) {
            self::assertSame('Invalid response code', $e->getMessage());
        }
        self::assertSame('{"error":"unavailable"}', $state->getErrorOutput());
        self::assertFalse($task->next($state));
        self::assertSame(['error'], array_column(array_filter($this->logs, static fn (array $log): bool => 'error' === $log['level']), 'level'));
        self::assertSame(["Paginated read of '/books' stopped on page 2 by an error: the read is incomplete"], $this->getMessages('warning'));

        // The next input starts a new read from the first page
        $state->setErrorOutput(null);
        self::assertSame(['[1]'], $this->read($task, $state));
        self::assertSame('https://example.com/api/books?page=1', $this->requests[2]['url']);
    }

    /**
     * @return iterable<string, array{string, non-empty-string}>
     */
    public static function provideInvalidBodies(): iterable
    {
        yield 'not JSON' => ['<html>', 'The response body is not valid JSON'];
        yield 'items not a list' => ['{"data":{"a":1}}', 'The value at items_path "[data]" is not a list of items, array given'];
        yield 'items not an array' => ['{"data":"a"}', 'The value at items_path "[data]" is not a list of items, string given'];
        yield 'body not an array' => ['"a"', 'Cannot read "[data]" in the response body: string given'];
    }

    /**
     * @param non-empty-string $message
     */
    #[DataProvider('provideInvalidBodies')]
    public function testInvalidBody(string $body, string $message): void
    {
        [$task, $state] = $this->createTask(['pagination' => ['type' => 'page', 'items_path' => '[data]']], [new MockResponse($body)], TaskConfiguration::STRATEGY_SKIP);

        try {
            $task->execute($state);
            self::fail('The task must fail');
        } catch (RestRequestException $e) {
            self::assertStringStartsWith($message, $e->getMessage());
        }
        // The page is not output, its body goes to the error outputs
        self::assertNull($state->getOutput());
        self::assertSame($body, $state->getErrorOutput());
        self::assertFalse($task->next($state));
    }

    public function testInvalidCursor(): void
    {
        [$task, $state] = $this->createTask(['pagination' => ['type' => 'cursor', 'next_path' => '[next]']], [$this->json(['next' => ['a']])]);

        $this->expectException(RestRequestException::class);
        $this->expectExceptionMessage('The value at next_path "[next]" must be a string or an integer, array given');
        $task->execute($state);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function provideEmptyBodies(): iterable
    {
        yield '204 No Content' => [new MockResponse('', ['http_code' => 204])];
        yield 'empty body' => [new MockResponse(' ')];
    }

    #[DataProvider('provideEmptyBodies')]
    public function testEmptyBodyEndsThePagination(MockResponse $response): void
    {
        [$task, $state] = $this->createTask(['pagination' => ['type' => 'cursor', 'next_path' => '[next]']], [$this->json(['next' => 'A']), $response]);

        self::assertSame(['{"next":"A"}'], $this->read($task, $state));
        self::assertCount(2, $this->requests);
    }

    public function testInputOverridesTheOptions(): void
    {
        [$task, $state] = $this->createTask(['pagination' => ['type' => 'page']], [$this->json([])]);
        $state->setInput(['url' => '/authors', 'method' => 'POST', 'data' => ['name' => 'Hugo']]);

        $this->read($task, $state);

        self::assertSame([['method' => 'POST', 'url' => 'https://example.com/api/authors', 'body' => '{"name":"Hugo","page":1}']], $this->requests);
    }

    /**
     * @return iterable<string, array{mixed, non-empty-string}>
     */
    public static function provideInvalidInputs(): iterable
    {
        yield 'pagination' => [['pagination' => ['type' => 'cursor']], 'The "pagination" option of PaginatedRequestTask cannot be overridden by the input'];
        yield 'unknown key' => [['valid_response_code' => [500]], 'Unknown input key "valid_response_code" of PaginatedRequestTask'];
        yield 'other method' => [['method' => 'PUT'], 'PaginatedRequestTask sends GET or POST requests, PUT given'];
        yield 'data string' => [['data' => 'a=1'], 'The data of PaginatedRequestTask must be an array or null, string given'];
        yield 'url not a string' => [['url' => 1], 'The "url" input key of PaginatedRequestTask must be a string, int given'];
        yield 'headers not an array' => [['headers' => 'X-A: 1'], 'The "headers" input key of PaginatedRequestTask must be an array, string given'];
        yield 'expects not JSON' => [['expects' => 'text/csv'], 'The pagination type "page" reads the response body as JSON: "expects" must be a JSON media type, "text/csv" given'];
        yield 'not an array' => ['/books', 'PaginatedRequestTask expects an array or empty input, string given'];
    }

    /**
     * @param non-empty-string $message
     */
    #[DataProvider('provideInvalidInputs')]
    public function testInvalidInput(mixed $input, string $message): void
    {
        [$task, $state] = $this->createTask(['pagination' => ['type' => 'page']], [$this->json([])]);
        $state->setInput($input);

        try {
            $task->execute($state);
            self::fail('The task must fail');
        } catch (UnexpectedValueException $e) {
            self::assertStringStartsWith($message, $e->getMessage());
        }
        self::assertSame([], $this->requests);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, class-string<\Throwable>, non-empty-string}>
     */
    public static function provideInvalidOptions(): iterable
    {
        yield 'other method' => [['method' => 'PUT', 'pagination' => ['type' => 'page']], InvalidOptionsException::class, 'The option "method" with value "PUT" is invalid'];
        yield 'data string' => [['data' => 'a=1', 'pagination' => ['type' => 'page']], InvalidOptionsException::class, 'The option "data" with value "a=1" is expected to be of type "array" or "null"'];
        yield 'no pagination' => [[], MissingOptionsException::class, 'The required option "pagination[type]" is missing.'];
        yield 'unknown type' => [['pagination' => ['type' => 'range']], InvalidOptionsException::class, 'The option "pagination[type]" with value "range" is invalid'];
        yield 'offset without limit' => [['pagination' => ['type' => 'offset', 'limit_parameter' => 'size']], InvalidOptionsException::class, 'The option "pagination[limit]" is required by the type "offset"'];
        yield 'offset without limit_parameter' => [['pagination' => ['type' => 'offset', 'limit' => 10]], InvalidOptionsException::class, 'The option "pagination[limit_parameter]" is required by the type "offset"'];
        yield 'limit_parameter without limit' => [['pagination' => ['type' => 'page', 'limit_parameter' => 'size']], InvalidOptionsException::class, 'The option "pagination[limit_parameter]" requires "pagination[limit]"'];
        yield 'items_path with cursor' => [['pagination' => ['type' => 'cursor', 'next_path' => '[next]', 'items_path' => '[data]']], InvalidOptionsException::class, 'The option "pagination[items_path]" is not used by the type "cursor".'];
        yield 'items_path with link' => [['pagination' => ['type' => 'link', 'items_path' => '[data]']], InvalidOptionsException::class, 'The option "pagination[items_path]" is not used by the type "link".'];
        yield 'limit with cursor' => [['pagination' => ['type' => 'cursor', 'next_path' => '[next]', 'limit' => 10]], InvalidOptionsException::class, 'The option "pagination[limit]" is not used by the type "cursor".'];
        yield 'limit_parameter with link' => [['pagination' => ['type' => 'link', 'limit_parameter' => 'size']], InvalidOptionsException::class, 'The option "pagination[limit_parameter]" is not used by the type "link".'];
        yield 'start with cursor' => [['pagination' => ['type' => 'cursor', 'next_path' => '[next]', 'start' => 1]], InvalidOptionsException::class, 'The option "pagination[start]" is not used by the type "cursor".'];
        yield 'parameter with link' => [['pagination' => ['type' => 'link', 'parameter' => 'page']], InvalidOptionsException::class, 'The option "pagination[parameter]" is not used by the type "link".'];
        yield 'zero limit' => [['pagination' => ['type' => 'page', 'limit' => 0]], InvalidOptionsException::class, 'The option "pagination[limit]" with value 0 is invalid.'];
        yield 'limit as a string' => [['pagination' => ['type' => 'page', 'limit' => '10']], InvalidOptionsException::class, 'The option "pagination[limit]" with value "10" is expected to be of type "int" or "null"'];
        yield 'zero max_pages' => [['pagination' => ['type' => 'page', 'max_pages' => 0]], InvalidOptionsException::class, 'The option "pagination[max_pages]" with value 0 is invalid.'];
        yield 'cursor without next_path' => [['pagination' => ['type' => 'cursor']], InvalidOptionsException::class, 'The option "pagination[next_path]" is required by the type "cursor".'];
        yield 'next_path with page' => [['pagination' => ['type' => 'page', 'next_path' => '[next]']], InvalidOptionsException::class, 'The option "pagination[next_path]" is not used by the type "page".'];
        yield 'invalid property path' => [['pagination' => ['type' => 'page', 'items_path' => '[data']], InvalidOptionsException::class, 'The option "pagination[items_path]" is not a valid property path'];
        yield 'null parameter' => [['pagination' => ['type' => 'page', 'parameter' => null]], InvalidOptionsException::class, 'The option "pagination[parameter]" is required by the type "page".'];
        yield 'null start' => [['pagination' => ['type' => 'offset', 'limit' => 1, 'limit_parameter' => 'size', 'start' => null]], InvalidOptionsException::class, 'The option "pagination[start]" is required by the type "offset".'];
        yield 'expects not JSON' => [['expects' => 'application/xml', 'pagination' => ['type' => 'cursor', 'next_path' => '[next]']], UnexpectedValueException::class, 'The pagination type "cursor" reads the response body as JSON'];
        yield 'expects not JSON with a link in the body' => [['expects' => 'text/html', 'pagination' => ['type' => 'link', 'next_path' => '[next]']], UnexpectedValueException::class, 'The pagination type "link" reads the response body as JSON'];
    }

    /**
     * @param array<string, mixed>     $options
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('provideInvalidOptions')]
    public function testInvalidOptions(array $options, string $exception, string $message): void
    {
        $this->expectException($exception);
        $this->expectExceptionMessage($message);
        $this->createTask($options, []);
    }

    public function testJsonMediaTypes(): void
    {
        [$task, $state] = $this->createTask(['expects' => 'application/vnd.api+json', 'pagination' => ['type' => 'page']], [$this->json([])]);
        $task->execute($state);

        // The link header is not decoded
        [$task, $state] = $this->createTask(['expects' => 'text/csv', 'pagination' => ['type' => 'link']], [new MockResponse('a;b')]);
        self::assertSame(['a;b'], $this->read($task, $state));
    }

    public function testOneDebugLogPerPage(): void
    {
        [$task, $state] = $this->createTask(
            ['log_response' => true, 'pagination' => ['type' => 'link']],
            [new MockResponse('[1]', ['response_headers' => ['Link: </api/books?private_token=SECRET&page=2>; rel="next"']]), new MockResponse('[2]')]
        );

        $this->read($task, $state);

        self::assertSame(
            [
                "Sending request GET to '/books' (page 1)",
                "Response received from '/books' (page 1)",
                "Sending request GET to 'https://example.com/api/books?private_token=***&page=2' (page 2)",
                "Response received from 'https://example.com/api/books?private_token=***&page=2' (page 2)",
            ],
            $this->getMessages('debug')
        );
        self::assertSame([1, 1, 2, 2], array_column(array_column($this->logs, 'context'), 'page'));
        self::assertStringNotContainsString('SECRET', json_encode($this->logs, \JSON_THROW_ON_ERROR));
    }

    public function testResetForgetsTheRead(): void
    {
        [$task, $state] = $this->createTask(['pagination' => ['type' => 'page']], [$this->json([1]), $this->json([1])]);

        $task->execute($state);
        self::assertTrue($task->next($state));
        $task->reset();
        $task->execute($state);

        self::assertSame(['https://example.com/api/books?page=1', 'https://example.com/api/books?page=1'], array_column($this->requests, 'url'));
    }

    /**
     * Executes the task until its last page, as the process manager does, and returns the outputs.
     *
     * @return list<mixed>
     */
    private function read(PaginatedRequestTask $task, ProcessState $state): array
    {
        $outputs = [];
        do {
            $state->setSkipped(false);
            $state->setOutput(null);
            $task->execute($state);
            if (!$state->isSkipped()) {
                $outputs[] = $state->getOutput();
            }
        } while ($task->next($state));

        return $outputs;
    }

    /**
     * @param array<mixed> $data
     */
    private function json(array $data): MockResponse
    {
        return new MockResponse(json_encode($data, \JSON_THROW_ON_ERROR));
    }

    /**
     * @return list<string>
     */
    private function getMessages(string $level): array
    {
        return array_column(array_values(array_filter($this->logs, static fn (array $log): bool => $level === $log['level'])), 'message');
    }

    /**
     * @param array<string, mixed> $options
     * @param list<MockResponse>   $responses
     * @param array<string, mixed> $context
     *
     * @return array{PaginatedRequestTask, ProcessState}
     */
    private function createTask(array $options, array $responses, string $errorStrategy = TaskConfiguration::STRATEGY_STOP, array $context = []): array
    {
        $this->responses = $responses;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $body = $options['body'] ?? '';
            $this->requests[] = ['method' => $method, 'url' => $url, 'body' => \is_string($body) ? $body : ''];
            $response = array_shift($this->responses);
            self::assertNotNull($response, "Unexpected request {$method} {$url}");

            return $response;
        });
        $onLog = function (string $level, string $message, array $context): void {
            $this->logs[] = ['level' => $level, 'message' => $message, 'context' => $context];
        };
        $logger = new class($onLog) extends AbstractLogger {
            public function __construct(private readonly \Closure $onLog)
            {
            }

            /**
             * @param array<mixed> $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                ($this->onLog)(\is_string($level) ? $level : '', (string) $message, $context);
            }
        };

        $client = new Client($httpClient, $logger, 'api', self::BASE_URI);
        $registry = new ClientRegistry(new ServiceLocator(['api' => static fn (): Client => $client]));

        $processConfiguration = new ProcessConfiguration('test', []);
        $state = new ProcessState($processConfiguration, new ProcessHistory($processConfiguration));
        $state->setContextualOptionResolver(new ContextualOptionResolver());
        $state->setContext($context);
        $state->reset(true);
        $state->setTaskConfiguration(new TaskConfiguration('read', PaginatedRequestTask::class, $options + [
            'client' => 'api',
            'url' => '/books',
        ], errorStrategy: $errorStrategy));

        $task = new PaginatedRequestTask($logger, $registry, PropertyAccess::createPropertyAccessor());
        $task->initialize($state);

        return [$task, $state];
    }
}
