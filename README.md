<p align="center">
  <a href="https://perfbase.com">
    <img src="https://cdn.perfbase.com/img/logo-full.svg" alt="Perfbase" width="300">
  </a>
</p>

<h3 align="center">Perfbase for Yii 3</h3>
<p align="center">
  Yii 3 integration for <a href="https://perfbase.com">Perfbase</a>.
</p>

<p align="center">
  <a href="https://packagist.org/packages/perfbase/yii3"><img src="https://img.shields.io/packagist/v/perfbase/yii3" alt="Packagist Version"></a>
  <a href="https://github.com/perfbaseorg/yii3/blob/main/LICENSE.txt"><img src="https://img.shields.io/packagist/l/perfbase/yii3" alt="License"></a>
  <a href="https://github.com/perfbaseorg/yii3/actions/workflows/ci.yml"><img src="https://img.shields.io/github/actions/workflow/status/perfbaseorg/yii3/ci.yml?branch=main" alt="CI"></a>
  <img src="https://img.shields.io/badge/php-8.2%2B-blue" alt="PHP Version">
  <img src="https://img.shields.io/badge/yii-3.x-blue" alt="Yii Version">
</p>

This package is a thin adapter over [`perfbase/php-sdk`](https://packagist.org/packages/perfbase/php-sdk). It keeps the framework layer thin and pushes transport, extension access, and submission behavior into the shared SDK.

## Scope

v1 supports:

- HTTP profiling through PSR-15 middleware
- Console command profiling through Symfony Console events
- Sending each trace at once, or in bulk through the database or files

v1 does not support:

- Queue or worker profiling
- Scheduler-specific profiling
- Yii-specific profiler UI

## Requirements

- PHP `>=8.2 <8.7` (Yii packages currently declare support up to PHP 8.5)
- `yiisoft/yii-http` `^1.1`
- `yiisoft/yii-console` `^2.4`
- `perfbase/php-sdk` `^1.11`
- The Perfbase PHP extension installed for the target PHP runtime

## Installation

```bash
composer require perfbase/yii3
```

The package ships Yii config-plugin files that are discovered automatically by `yiisoft/config`.
Override `params['perfbase']` in your application config as needed, for example in `config/common/params.php`:

```php
return [
    'perfbase' => [
        'enabled' => true,
        'api_key' => $_ENV['PERFBASE_API_KEY'] ?? '',
        'sample_rate' => 0.1,
        'app_version' => '1.0.0',
    ],
];
```

## Configuration

These are the effective defaults for `params['perfbase']`:

```php
[
    'enabled' => false,
    'debug' => false,
    'log_errors' => true,
    'api_key' => '',
    'api_url' => 'https://ingress.perfbase.cloud',
    'sample_rate' => 0.1,
    'profile_http_status_codes' => [...range(200, 299), ...range(500, 599)],
    'timeout' => 10,
    'proxy' => null,
    'flags' => \Perfbase\SDK\FeatureFlags::DefaultFlags,
    'app_version' => '',
    'sending' => [
        'mode' => 'sync', // sync, database or file
        'max_megabytes' => 100,
        'max_age_hours' => 24,
        'database' => ['connection' => null, 'table' => '{{%perfbase_traces}}'],
        'file' => ['path' => null], // null: @runtime/perfbase
    ],
    'include' => [
        'http' => ['*'],
        'console' => ['*'],
    ],
    'exclude' => [
        'http' => [],
        'console' => ['serve', 'queue:listen', 'queue:listen-all', 'queue:run', 'queue:consume'],
    ],
]
```

`yiisoft/config` merges list arrays by appending, so a list shipped in package params could never be narrowed by your application. The package params therefore leave out `include`, `exclude` and `profile_http_status_codes`; the values above apply in code when you do not set them, and whatever you set replaces them.

Notes:

- `sample_rate` must be numeric between `0.0` and `1.0`
- values read from environment variables may be strings: `enabled`, `debug` and `log_errors` accept `true`/`false`/`1`/`0`/`yes`/`no`/`on`/`off`; `flags` and `timeout` accept digit strings; blank `api_url`, `proxy`, `flags` or `timeout` fall back to the defaults
- `flags` is the SDK `FeatureFlags` bitmask. The default `FeatureFlags::DefaultFlags` enables every feature except `TrackCpuTime`, `TrackMemoryAllocation` and `TrackProcessList` (the list of running programs); `TrackHost` adds a description of the server. `0` enables every feature except the opt-in flags `UsePreciseClock`, `TrackCpuTime` and `TrackProcessList`; a mask containing only opt-in flags adds them to that set, and any mask containing a regular flag is used exactly
- `profile_http_status_codes` defaults to `[...range(200, 299), ...range(500, 599)]`. Add codes such as `404` if you want to keep them, or set it to `[]` to disable HTTP trace submission entirely.
- `environment` comes from `YII_ENV`, otherwise `production`
- `app_version` is application-defined

## HTTP Integration

HTTP profiling is middleware-based through [`PerfbaseHttpMiddleware.php`](src/Middleware/PerfbaseHttpMiddleware.php).

The package registers the middleware service through Yii config-plugin. Add it to your HTTP middleware pipeline where you want profiling to wrap application handling:

```php
use Perfbase\Yii3\Middleware\PerfbaseHttpMiddleware;

return [
    PerfbaseHttpMiddleware::class,
    // other middleware...
];
```

Behavior:

- starts profiling before delegating to the next handler
- renders the view before the trace ends. Yii by default renders it after all middleware, when the response is sent; the response stays the same
- downloads and streamed bodies are not read, so what makes them while they are sent is not in the trace
- captures response status on success
- on failure, records the exception class name in the `exception` attribute, never the message
- HTTP traces are only submitted when the response status code is in `profile_http_status_codes`
- always stops profiling in `finally`

HTTP attributes include:

- `source=http`
- `action`
- `http_method`
- `http_url`
- `http_status_code`
- `user_ip`
- `user_agent`
- `user_id` when available
- `hostname`
- `environment`
- `app_version`
- `php_version`

Route metadata behavior:

- when `yiisoft/router` is installed, the matched pattern from `Yiisoft\Router\CurrentRoute` becomes the action (`GET /articles/{id}`). The router fills it while the inner handler runs, so it is read after the handler returns; include/exclude filters, which run before the handler, see the request path and any route attributes below
- route template is otherwise resolved from request attributes such as `routePattern`, `route`, or `_route`
- route name is resolved from `routeName` or `route_name`
- controller metadata is resolved from `controller` or `action`
- without route metadata the action falls back to the request path
- `user_id` is read from the `userId` / `user_id` attributes, or from `getId()` / `getUserIdentifier()` on an `identity` / `user` attribute
- `user_agent` and `user_ip` fall back to the PSR-7 request for worker runtimes where `$_SERVER` is not per request
- `http_url` is the full request URL including the query string, passed through the SDK `UrlSanitizer`: values of credential-looking parameters (`token`, `password`, `api_key`, `signature`, `nonce`, session IDs, `email`, and similar) become `REDACTED`, and user info and fragments are dropped. `action` never contains the query string

## Console Integration

Console profiling is wired through [`ConsoleProfilerSubscriber.php`](src/EventSubscriber/ConsoleProfilerSubscriber.php), which subscribes to Symfony Console events used by Yii3 console packages.

The package registers console event listeners through Yii config-plugin, so no manual event-dispatcher wiring is required in standard Yii3 apps.

Subscribed events:

- `ConsoleEvents::COMMAND`
- `ConsoleEvents::ERROR`
- `ConsoleEvents::TERMINATE`

Behavior:

- the span is named `cli` and the action is the command name. Earlier releases named this span `artisan`.
- lifecycles are keyed by the input object identity
- long-running commands are excluded by default: `serve` (yiisoft/yii-console) and the yiisoft/queue workers (`queue:listen`, `queue:listen-all`, `queue:run`, `queue:consume`). A trace started for these would only end when the process exits. If you set `exclude.console`, include these entries again
- the exception class name (never the message) is attached on `ERROR`
- a command run inside a profiled request or command gets no trace of its own; its calls are part of the outer trace
- exit codes are attached on `TERMINATE`
- lifecycle state is cleaned up even when command execution fails

## Sending

| `sending.mode` | What happens | Choose it when |
| --- | --- | --- |
| `sync` (default) | Each trace is sent when its request or command ends | You want no setup and can spare the upload time |
| `database` | The trace is saved as one row; `./yii perfbase:sync` sends rows in bulk | Requests should wait for one database insert, not for an upload, or you have several servers |
| `file` | The trace is saved as one file in `@runtime/perfbase`; `./yii perfbase:sync` sends them | Requests should wait for one local file write only, and you want no database writes |

```php
'perfbase' => [
    // ...
    'sending' => ['mode' => $_ENV['PERFBASE_SENDING'] ?? 'sync'],
],
```

Settings you leave out keep their defaults. Web and console need the same
`sending` settings: keep them in the params both load. The commands
`perfbase:sync` and `perfbase:clear` are registered through the package's params.

### The `database` mode

It needs [`yiisoft/db`](https://github.com/yiisoft/db) (1.3 or 2) with a MySQL,
MariaDB, PostgreSQL or SQLite connection in the container, by default as
`Yiisoft\Db\Connection\ConnectionInterface`. Name another container id in
`sending.database.connection`.

Create the table with
[`yiisoft/db-migration`](https://github.com/yiisoft/db-migration). Add the
package's namespace to its params, then migrate:

```php
'yiisoft/db-migration' => [
    'sourceNamespaces' => ['App\\Migration', 'Perfbase\\Yii3\\Migration'],
],
```

```bash
./yii migrate:up
```

(List your own namespaces too; `App\Migration` stands for them.) Without
`yiisoft/db-migration`, run the statements that
`BufferFactory::database()->createTableSql()` returns, once.

### Cron

Send every minute:

```cron
* * * * * cd /path/to/your/app && ./yii perfbase:sync --no-interaction > /dev/null 2>&1
```

- `./yii perfbase:sync --dry-run` shows how much is waiting, and where.
- `./yii perfbase:clear` deletes what is waiting. It asks first; `--force` does not, and without a terminal nothing is deleted unless you give it.
- `./yii perfbase:show` prints the newest waiting trace. See [Show what is sent](#show-what-is-sent).
- With `file`, only the owner can read the folder, so run cron as the same user as your app. Each server has its own folder and needs its own cron entry.
- The `file` mode's default folder comes from the `@runtime` alias (`yiisoft/aliases`). Without that alias, set `sending.file.path`; until you do, traces are sent at once and the log says so. A folder inside `@public` is refused the same way.
- With `database`, a connection of its own keeps traces out of your app's transactions. In a transaction of your app's, a trace is committed or rolled back with it.
- The package writes traces through the connection's PDO, so that they do not appear in the query log or profiler.
- A PSR-16 cache in the container (`Psr\SimpleCache\CacheInterface`) is used to remember the buffer's size; without one the package keeps it in `@runtime/perfbase-cache`.
- `sync` never touches the database, the cache or the file system.

### Limits

- Buffer full (100 MB): new traces are dropped, with at most one log line per hour. The size is remembered for 10 seconds, so it can run slightly over.
- Trace older than 24 hours: deleted unsent, and the number is logged.
- Ingest unreachable, key refused or monthly limit reached: everything waits for the next run, and `perfbase:sync` exits with 1.
- A trace the ingest will never accept (too large or malformed): deleted and logged.
- One upload may take 60 seconds; `timeout` only limits how long connecting may take.
- A run sends at most 100 traces or 16 MB per request and stops after 50 seconds. Two runs at once do not send a trace twice.
- A run that is killed loses nothing; its traces are free again after 2 minutes. A trace the ingest had already accepted may then be sent twice.
- A trace that cannot be saved is dropped and logged; your request is not affected.

Messages of this part go to PHP's `error_log`, as the adapter's other messages do.

## Show what is sent

`perfbase:show` prints a trace in readable form and sends nothing: its attributes, calls, queries, messages and server details.

```bash
./yii perfbase:show --run="orders:import --limit=5"   # run a command and print its trace
./yii perfbase:show   # the newest trace that waits (database or file)
```

`--run` really runs the command. It ignores the sample rate, but not your `include` and `exclude` lists. It needs an extension that has `perfbase_decode()`.

## Filters

Supported contexts:

- `http`
- `console`

Supported filter styles:

- `*`
- `.*`
- glob patterns such as `cache/*`
- regex patterns such as `/^GET \/api\//`

Example:

```php
'perfbase' => [
    'include' => [
        'http' => ['route/*', '/^GET \\/api\\//'],
        'console' => ['cache/*', 'migrate'],
    ],
    'exclude' => [
        'http' => ['debug/*'],
        'console' => ['help'],
    ],
],
```

## Error Handling

The adapter is fail-open:

- SDK init failures degrade to a no-op
- missing extension degrades to a no-op
- disabled or filtered requests and commands never build the SDK client, so a disabled install without an API key logs nothing
- submit failures, including an exception thrown by the SDK's `submitTrace()`, do not break request or command execution; the application's response is returned and its own exceptions are rethrown

The trace is cleared after every profiled request and command, also when the upload fails. In `sync` mode a failed trace is dropped, not retried; the other modes keep it (see [Sending](#sending)).

Behavior:

- `debug=false`: swallow and optionally log errors
- `debug=true`: rethrow adapter/runtime errors

## Runtime Architecture

Primary entry points:

- package config files in `config/`
- [`ConfigProvider.php`](src/ConfigProvider.php)
- [`PerfbaseHttpMiddleware.php`](src/Middleware/PerfbaseHttpMiddleware.php)
- [`ConsoleProfilerSubscriber.php`](src/EventSubscriber/ConsoleProfilerSubscriber.php)
- lifecycle classes in [`src/Lifecycle`](src/Lifecycle)
- support helpers in [`src/Support`](src/Support)

`ConfigProvider` owns default configuration only. Yii integration wiring is delivered through `config/params.php`, `config/di.php`, `config/di-web.php`, and `config/events-console.php`.

Single traces are sent by the SDK; [`src/Buffer`](src/Buffer) keeps traces and sends them in bulk.

## Development

Verify locally with:

```bash
composer install
composer run test
composer run phpstan
```

## Limitations

- No queue support in v1
- No scheduler-specific integration in v1
- No Yii-specific debug toolbar integration
- HTTP middleware must be added to the host application's middleware pipeline

## Documentation

Full documentation is available at [perfbase.com/docs](https://perfbase.com/docs).

- **Docs**: [perfbase.com/docs](https://perfbase.com/docs)
- **Issues**: [github.com/perfbaseorg/yii3/issues](https://github.com/perfbaseorg/yii3/issues)
- **Support**: [support@perfbase.com](mailto:support@perfbase.com)

## License

Apache-2.0. See [LICENSE.txt](LICENSE.txt).
