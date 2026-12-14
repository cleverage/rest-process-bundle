## Prerequisite

PHP 8.3 or later and Symfony 7.4 or 8.x are required.

CleverAge/ProcessBundle 6 must be [installed](https://github.com/cleverage/process-bundle/blob/main/docs/01-quick_start.md#installation).

## Installation

Make sure Composer is installed globally, as explained in the [installation chapter](https://getcomposer.org/doc/00-intro.md)
of the Composer documentation.

Open a command console, enter your project directory and install it using composer:

```bash
composer require cleverage/rest-process-bundle
```

Remember to add the following line to `config/bundles.php` (not required if Symfony Flex is used):

```php
CleverAge\RestProcessBundle\CleverAgeRestProcessBundle::class => ['all' => true],
```

## Configuration

The bundle has no configuration of its own. Its tasks are registered as services (non-shared) and are used in your
processes by their code, `rest_request` and `rest_paginated_request` (`task: rest_request`, see the
[task definition](https://github.com/cleverage/process-bundle/blob/main/docs/reference/02-task_definition.md)).

Their service id is their class name. They are private services: they are only fetched by the task registry of
`cleverage/process-bundle`, not directly from the service container.

Each API is accessed through a [REST client](reference/client.md): a
service tagged `cleverage.rest.client` with a unique code, holding the base URI of the API.

```yaml
# config/services.yaml
services:
  app.cleverage_rest_process.client.apicarto_ign:
    class: CleverAge\RestProcessBundle\Client\Client
    arguments:
      $httpClient: '@http_client'
      $logger: '@logger'
      $code: 'apicarto_ign'
      $uri: 'https://apicarto.ign.fr/api'
    tags:
      - { name: cleverage.rest.client, code: apicarto_ign }
```

With autoconfiguration, the `#[AsRestClient(code: 'apicarto_ign')]` attribute on a class extending `Client` adds the
same tag (see [REST client](reference/client.md)).

The [RequestTask](reference/tasks/request_task.md) then references this client by its code:

```yaml
# Task configuration level
fetch:
  task: rest_request
  options:
    client: apicarto_ign
    url: '/codes-postaux/communes/{codePostal}'
    method: GET
    url_parameters: { codePostal: '{{ codePostal }}' }
```

No option can be configured under `cleverage_rest_process`: a key there is rejected when the container is compiled
(`Unrecognized option "foo" under "cleverage_rest_process"`).

## Documentation

- Cookbooks
    - [Fetch API data into DTOs](cookbooks/api_to_dto.md)
    - [Push CSV lines to an API](cookbooks/csv_to_api.md)
- Reference
    - [REST client](reference/client.md)
    - Tasks
        - [PaginatedRequestTask](reference/tasks/paginated_request_task.md)
        - [RequestTask](reference/tasks/request_task.md)
- [CleverAge/ProcessBundle documentation](https://github.com/cleverage/process-bundle/blob/main/docs/index.md)

## Exceptions

The exceptions named without namespace in the reference pages (e.g. `UnexpectedValueException`) are the ones of the
bundle, `CleverAge\RestProcessBundle\Exception\*`: they extend the SPL exceptions of the same name and implement
`CleverAge\ProcessBundle\Exception\ProcessExceptionInterface`, so that all the errors of the process bundles can be
caught at once.
