Upgrade Guide
=============

## v4.0

### PHP, Symfony and ProcessBundle versions

PHP 8.2 and Symfony 6.4 are no longer supported: upgrade to PHP 8.3 or later, to Symfony 7.4 or 8.x and to
`cleverage/process-bundle` 6 (see its `UPGRADE.md`) before installing v4.0 (Composer keeps the bundle on v3
otherwise).

### Removal of the code deprecated in 3.x

The deprecations of 3.x are removed: fix the `Since cleverage/rest-process-bundle 3.x` notices of your logs before
upgrading.

#### Configuration key

A key under `cleverage_rest_process` is rejected (it was ignored with a deprecation since 3.3): `cache:clear` fails
with `Unrecognized option "foo" under "cleverage_rest_process"`. The bundle has no configuration: remove the key
(`cleverage_rest_process: ~` is still accepted).

#### Tasks and service container

The task is a private service and its former id is removed (deprecated alias since 3.3):

| Removed service id                    | Class         | Code           |
|---------------------------------------|---------------|----------------|
| `cleverage_rest_process.task.request` | `RequestTask` | `rest_request` |

Reference it by its code in the processes (`task: rest_request`). `$container->get(RequestTask::class)` fails: use
dependency injection, or in a functional test the test container (`static::getContainer()->get()`). The registry keeps
its id, `cleverage_rest_process.registry.client`, and its `ClientRegistry` alias.

#### Client registry

- The `code` of a client is required (deprecated without it since 3.3): a service tagged `cleverage.rest.client`
  without `code` fails the container compilation with
  `The "<id>" REST client service (<class>) is tagged "cleverage.rest.client" without a "code" attribute: ...`. Declare
  its code (the one returned by `getCode()`) with the `#[AsRestClient(code: 'my_client')]` attribute or the `code`
  attribute of the tag (`{ name: cleverage.rest.client, code: my_client }`). An abstract service tagged without `code`
  is skipped (its child definitions are registered with their own tags), an abstract service tagged with a `code` fails
  the container compilation;
- `ClientRegistry::addClient()` is removed (deprecated since 3.3): tag the client service instead;
- the service locator of the clients is a required argument of the `ClientRegistry` constructor. In your tests, build
  the registry with a locator: `new ClientRegistry(new ServiceLocator(['my_client' => static fn () => $client]))`.

#### `ClientInterface::getUri()`

`ClientInterface::geUri()` is replaced by `getUri(): string`, and `Client::geUri()` is removed (deprecated since 3.2):
call `getUri()`, and implement it in your clients not extending `Client` (PHP fails with
`contains 1 abstract method and must therefore be declared abstract or implement the remaining methods` otherwise).
Remove your own `geUri()` methods.

#### Final classes

`RequestTask`, `ClientRegistry` and `CleverAgeRestProcessBundle` are `final` (`@final since 3.3`): a class extending
one of them fails with `Class ... cannot extend final class ...`, and PHPUnit can no longer create a mock or a stub of
them. Write your own task (extending `AbstractConfigurableTask`) or client instead, and build the real classes in your
tests. `Client` and the exceptions stay open.

## v3.3

Unless stated otherwise, the deprecations below trigger a notice (`Since cleverage/rest-process-bundle 3.3: ...`) and
will be removed in 4.0.

### Process bundle 5.4

`cleverage/process-bundle` `^5.4` is required: follow its
[upgrade guide](https://github.com/cleverage/process-bundle/blob/main/UPGRADE.md#v54).

### Configuration key

The configuration key of the bundle is `cleverage_rest_process`: `clever_age_rest_process` is no longer recognized.
The bundle has no configuration, so remove the key: configuring one under `cleverage_rest_process` is deprecated (the
keys were ignored), it will be rejected in 4.0.

### Task code and service id

Reference the task by its code instead of its service:

```yaml
tasks:
    request:
        # Before (deprecated)
        service: '@CleverAge\RestProcessBundle\Task\RequestTask'
        # After
        task: rest_request
```

The service id of the task is its class name: the former id `cleverage_rest_process.task.request` is a deprecated
alias. Fetching the task from the service container (`$container->get()`) is deprecated: it will be private in 4.0.

### Client codes

Registering a client without code is deprecated: declare its code (the one returned by `getCode()`) with the
`#[AsRestClient(code: 'my_client')]` attribute or the `code` attribute of the `cleverage.rest.client` tag, so that it
is only instantiated when used. `ClientRegistry::addClient()` is deprecated.

```yaml
# config/services.yaml
App\Rest\MyClient:
    tags: [{ name: cleverage.rest.client, code: my_client }]
```

### Final classes

`RequestTask`, `ClientRegistry` and `CleverAgeRestProcessBundle` are marked `@final`, they will be `final` in 4.0
(extending them triggers a deprecation with the Symfony `DebugClassLoader`). `Client` and the exceptions stay open.
`CleverAgeRestProcessExtension` and `RegisterClientsPass` are `@internal`.

### Exceptions

The bundle throws exceptions implementing `ProcessExceptionInterface` of the process bundle, extending the exceptions
thrown before: existing `catch` blocks keep working. `RequestTask` throws a `RestRequestException` (instead of an
`\Exception`) for an invalid response code.

## v3.2

### Client URI

`ClientInterface::geUri()` and `Client::geUri()` are deprecated (typo), use `getUri()`: the notice is triggered since
3.3. Implement `getUri()` in your clients not extending `Client`, it will replace `geUri()` in `ClientInterface` in 4.0.

## v3.0

### PHP, Symfony and ProcessBundle versions

PHP 8.1 and Symfony 7.3 are no longer supported: upgrade to PHP 8.2 or later, to Symfony 6.4, 7.4 or 8.x and to
`cleverage/process-bundle` 5 (see its `UPGRADE.md`) before installing v3.0 (Composer keeps the bundle on v2
otherwise). There is no other change for the applications.
