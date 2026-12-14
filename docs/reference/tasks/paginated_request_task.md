PaginatedRequestTask
====================

Reads a paginated collection of a REST API through a registered [REST client](../client.md): sends the first request,
outputs its raw body, then requests the next page, and so on until the last one. The page is given by a number
(`?page=N`), an offset (`?offset=N`), a cursor read in the body, or a `next` link (`Link` header or body).

**One output per page**: the downstream tasks run once per page and the memory stays flat whatever the number of pages.
The pages are not merged: to process the items one by one, chain a deserializer then an
[InputIteratorTask](https://github.com/cleverage/process-bundle/blob/main/docs/reference/tasks/input_iterator_task.md);
to get a single list, chain an aggregator. To send a single request, use [RequestTask](request_task.md).

Task reference
--------------

* **Service**: `CleverAge\RestProcessBundle\Task\PaginatedRequestTask`
* **Code**: `rest_paginated_request` (`task: rest_paginated_request`)
* **Iterable task**

Accepted inputs
---------------

`array` or empty value (`null`, `[]`...): request options overriding the task options (shallow merge, the input wins),
as for [RequestTask](request_task.md). Allowed keys are `url`, `method` (`GET` or `POST`), `headers`, `url_parameters`,
`sends`, `expects` and `data` (`array` or `null`). The pagination starts again from the first page for each input.

Throw an `UnexpectedValueException`: a `pagination` key, any other key, another method, a `data` string, and any
other non-empty input (e.g. a `string`).

Possible outputs
----------------

`string`: the body of each page, not decoded, as returned by
`Symfony\Contracts\HttpClient\ResponseInterface::getContent(false)`. An empty page is not output (see
[Stop conditions](#stop-conditions)).

When a page fails (status code not in `valid_response_code`, body that cannot be read, pagination loop, `next` link
outside the base URI of the client), the body of that page is sent to the `error_outputs` and the page is not output.
A transport error (DNS failure, timeout...) gives no body: the `error_outputs` then receive the input of the task (see
[Errors](#errors)).

Options
-------

| Code                  | Type             | Required | Default            | Description                                                                                                                       |
|-----------------------|------------------|:--------:|--------------------|-----------------------------------------------------------------------------------------------------------------------------------|
| `client`              | `string`         |  **X**   |                    | Code of the [REST client](../client.md) to use (value returned by its `getCode()`)                                                |
| `url`                 | `string`         |  **X**   |                    | Path of the endpoint, appended to the client base URI. May contain `{placeholders}` replaced by `url_parameters`                  |
| `method`              | `string`         |          | `GET`              | `GET` or `POST` (search endpoints paginated in the body)                                                                          |
| `headers`             | `array`          |          | `[]`               | HTTP headers, as `name => value`                                                                                                  |
| `url_parameters`      | `array`          |          | `[]`               | List of `placeholder => value`, as for [RequestTask](request_task.md); not applied to a `next` link                             |
| `data`                | `array`, `null`  |          | `null`             | Payload of the request: query string for a `GET`, body for a `POST` (JSON when `sends` is `application/json`). The pagination parameters are added to it |
| `sends`               | `string`         |          | `application/json` | Value of the `Content-Type` header (not sent if empty)                                                                            |
| `expects`             | `string`         |          | `application/json` | Value of the `Accept` header. Must be a JSON media type (`application/json`, `application/vnd.api+json`...) when the body is read |
| `valid_response_code` | `array`          |          | `[200, 201, 204]`  | List of the HTTP status codes considered as a success                                                                             |
| `log_response`        | `bool`           |          | `false`            | Log the request options, and the status code, headers and content of the response of each page (`debug` level)                  |
| `pagination`          | `array`          |  **X**   |                    | How the next page is requested, see [`pagination` keys](#pagination-keys)                                                        |

### `pagination` keys

| Key               | Type            | Default                            | Used by              | Description                                                                                                                                       |
|-------------------|-----------------|------------------------------------|----------------------|---------------------------------------------------------------------------------------------------------------------------------------------------|
| `type`            | `string`        | **required**                       | all                  | `page`, `offset`, `cursor` or `link`                                                                                                              |
| `parameter`       | `string`,`null` | `page` / `offset` / `cursor`       | page, offset, cursor | Name of the parameter carrying the page number, the offset or the cursor, added at the root of `data`                                            |
| `start`           | `int`, `null`   | `1` (page), `0` (offset)           | page, offset         | Value of the first request                                                                                                                        |
| `limit_parameter` | `string`,`null` | `null`                             | page, offset         | Name of the page size parameter, added to `data` with `limit` in every request. **Required for `offset`**; requires `limit` |
| `limit`           | `int`, `null`   | `null`                             | page, offset         | Page size (> 0). **Required for `offset`**: it is the increment of the offset                                                                          |
| `items_path`      | `string`,`null` | `null` (root)                      | page, offset         | [Property path](https://symfony.com/doc/current/components/property_access.html#reading-from-arrays) of the list of items in the decoded body (e.g. `[data]`) |
| `next_path`       | `string`,`null` | `null`                             | cursor, link         | Property path of the next cursor (**required for `cursor`**), or of the `next` URL for `link` (instead of the `Link` header). Rejected for page and offset |
| `max_pages`       | `int`, `null`   | `null`                             | all                  | Safeguard: stops after this number of requests (> 0)                                                                                                   |

A key is required (as marked) or optional for the types listed in "Used by", and rejected for the other types (e.g.
`items_path` with `cursor`), as is a `null` value for a key required by the type: a key that would be ignored throws an
`InvalidOptionsException` when the task is initialized.

Options are resolved once per process execution: [contextual values](https://github.com/cleverage/process-bundle/blob/main/docs/01-quick_start.md#contextual-values)
like `'{{ code }}'` are allowed in any option, `pagination` included. `start`, `limit` and `max_pages` must be integers,
`limit` and `max_pages` greater than 0.

The property paths read the body decoded as an array: use the array syntax, `[meta][next_cursor]`, not
`meta.next_cursor`.

Pagination types
----------------

* `page`: sends `parameter=start`, then `start + 1`, `start + 2`...
* `offset`: sends `parameter=start`, then `start + limit`, `start + 2 × limit`...
* `cursor`: sends the first request without cursor, then `parameter=<cursor>`, the cursor being read at `next_path` in
  the decoded body of the previous page.
* `link`: requests the `next` URL given by the previous page: the `rel="next"` link of the `Link` response header
  ([RFC 8288](https://www.rfc-editor.org/rfc/rfc8288), GitHub / GitLab style), or the URL read at `next_path` in the
  decoded body (`next` of Django REST framework, `@odata.nextLink`, `_links.next.href` of HAL...).
    - A relative URL is resolved against the URL of the current request; the `.` and `..` segments of a relative path
      (`./books`, `../books`) are resolved, those of an absolute URL or path are rejected.
    - The `next` URL must be under the base URI of the client: same scheme, host (case-insensitive) and port, no user
      info, a path equal to the base path or under it, no `.` or `..` segment. Otherwise the page fails: the headers of
      the client (credentials) are never sent to another host chosen by the API response.
    - `GET`: the query string of the `next` URL is merged with `data`, the `next` URL winning on the same keys (e.g. an
      `api_key` given in `data` is kept). Each page starts again from the `data` of the first request: a key given by
      one link is not carried to the next pages. `POST`: the same body is sent again to the `next` URL.
    - The client receives the `next` URL as an absolute `url`: a custom client implementing `ClientInterface` must
      accept it (the default `Client` keeps an absolute URL under its base URI unchanged).

`page`, `offset`, `cursor`, and `link` with `next_path`, decode the body as JSON; the output stays the raw body.

Stop conditions
---------------

| Type             | Ends when                                                                                                         |
|------------------|-------------------------------------------------------------------------------------------------------------------|
| `page`, `offset` | the list at `items_path` is empty, `null` or missing; or it has fewer items than `limit`, when `limit_parameter` is set |
| `cursor`         | the value at `next_path` is `null`, `''` or missing                                                               |
| `link`           | no `rel="next"` link (or the value at `next_path` is `null`, `''` or missing)                                     |
| all              | the body is empty (e.g. `204 No Content`), or `max_pages` is reached                                              |

An empty page is not output: an empty body for every type, and an empty list at `items_path` for `page` and
`offset` (`cursor` and `link` do not read the items: their last page is output unless its body is empty).

The "fewer items than `limit`" rule saves the last empty request, but only applies when `limit_parameter` sends the
page size: without it, the API uses its own size. An API capping the page size below `limit` (e.g. `limit: 200` with a
maximum of 100) makes the read end after the first page: keep `limit` within the maximum of the API. `offset` requires
`limit_parameter`: without it, the API would use its own page size while the offset is increased by `limit`, skipping
items.

`max_pages` is logged as a `warning` only when a next page exists: a read whose last page is the `max_pages`-th ends
without warning. On that page, the next cursor or link is not checked (loop guard, base URI), since it is not
requested: the page is output.

Errors
------

All the requests and checks are done by `execute()`, so that the `error_strategy` of the task applies to them. When a
page fails, the read of the current input ends: the body of the failing page is sent to the `error_outputs`, the error
is logged (`REST request failed`, as for [RequestTask](request_task.md)) with a `warning` saying the read is
incomplete, and the next input starts a new read from the first page.

* `skip`: the pages already output are kept, and the downstream flushable tasks are flushed (e.g. the last batch of a
  `simple_batch`). The process goes on.
* `stop`: the process fails. The items held by the downstream tasks are not flushed (e.g. the pages buffered by a
  `simple_batch`).

A page also fails when:

* its body is not valid JSON, or the value at `items_path` is not a list (a JSON array), or the value at `next_path` is
  not a string or an integer;
* a cursor or a `next` link already requested in this read is returned again (pagination loop);
* with `page` or `offset`, the body is the same as the previous page (an API ignoring the page parameter);
* the `next` link is not under the base URI of the client.

Examples
--------

* `page` in `GET`
  - requests `/books?status=published&page=1&per_page=50`, then `page=2`... until a page holds fewer than 50 items in
    `data`

```yaml
# Task configuration level
read_books:
  task: rest_paginated_request
  options:
    client: domain_sample
    url: /books
    data: { status: published }
    pagination:
      type: page
      limit_parameter: per_page
      limit: 50
      items_path: '[data]'
      max_pages: 100
  outputs: [decode]
```

* `offset`
  - requests `/books?offset=0&limit=100`, then `offset=100`... until the list at `items` is empty or shorter than 100

```yaml
# Task configuration level
read_books:
  task: rest_paginated_request
  options:
    client: domain_sample
    url: /books
    pagination:
      type: offset
      limit_parameter: limit
      limit: 100
      items_path: '[items]'
  outputs: [decode]
```

* `cursor` in `POST`
  - sends `POST /books/search` with the JSON body `{"query": {"author": "Hugo"}}`, then
    `{"query": {"author": "Hugo"}, "cursor": "<next_cursor>"}`... until `meta.next_cursor` is empty

```yaml
# Task configuration level
search_books:
  task: rest_paginated_request
  options:
    client: domain_sample
    url: /books/search
    method: POST
    data: { query: { author: 'Hugo' } }
    pagination:
      type: cursor
      next_path: '[meta][next_cursor]'
  outputs: [decode]
```

* `link` from the `Link` header
  - requests `/books`, then the URL of `Link: <https://domain/api/books?page=2>; rel="next"`... until a response has no
    `next` link

```yaml
# Task configuration level
read_books:
  task: rest_paginated_request
  options:
    client: domain_sample
    url: /books
    pagination:
      type: link
  outputs: [decode]
```

* `link` read in the body
  - requests the URL given by `{"next": "https://domain/api/books?page=2", "results": [...]}`

```yaml
# Task configuration level
read_books:
  task: rest_paginated_request
  options:
    client: domain_sample
    url: /books
    pagination:
      type: link
      next_path: '[next]'
  outputs: [decode]
```

* Items processed one by one, then written by batches

```yaml
# Process configuration level
tasks:
  read_books:
    task: rest_paginated_request
    error_strategy: skip
    options:
      client: domain_sample
      url: /books
      pagination: { type: page, items_path: '[data]' }
    outputs: [decode]
    error_outputs: [log_error] # Receives the body of the failing page
  decode:
    task: transformer
    options:
      transformers:
        callback:
          callback: json_decode
          right_parameters: [true]
        property_accessor:
          property_path: '[data]'
    outputs: [iterate]
  iterate:
    task: input_iterator
    outputs: [batch]
  batch:
    task: simple_batch
    options: { batch_count: 100 }
    outputs: [write]
```

Notes
-----

* The end of the read of each input flushes the downstream flushable tasks, as for any iterable task: with
  `csv_reader → rest_paginated_request → simple_batch`, the batch is flushed after the last page of each CSV line.
* One `debug` log by page gives its number (`Sending request GET to '/books' (page 2)`); `log_response` logs each
  page.
* The logs mask the credentials as [RequestTask](request_task.md) does, and also the sensitive query parameters of the
  URLs given by the API (`?private_token=***`, and the `key`, `sig`, `auth`, `jwt` and `access_key` parameters), and
  their user info, in the request URL, in the `Link` header and in the message of a transport error. The error of a
  pagination loop gives the number of the page, not the cursor.
* The `next` links are given by the API: an API (or a compromised one) can make the task send the headers of the
  client to any path under its base URI, with the method of the task (`GET` or `POST`, and the same body). Give the
  client the narrowest base URI (e.g. `https://domain/api/v2` rather than `https://domain`).
* The HTTP client follows the redirections: Symfony HttpClient drops the `Authorization` and `Cookie` headers on a
  redirection to another host, not the other headers of the client (e.g. `X-Api-Key`). Disable the redirections
  (`max_redirects: 0` in the options of the HTTP client given to the client) when the API is not trusted.
* `log_response` logs the body of each page as is, cursors and links included: keep it for debugging.
* Retry and rate limiting are not handled by the task: decorate the `http_client` given to the client
  (`RetryableHttpClient`, `ThrottlingHttpClient`).
