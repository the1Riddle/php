# LogMachine PHP

LogMachine adds a colored console, plain text files and optional HTTP and Socket.IO forwarding to Monolog 3. It requires PHP 8.3.6 or newer.

## Installation

For the development release on the main branch, run

```bash
composer require bufferpunk/logmachine:dev-main
```

This installs the current main branch. To test changes on an unmerged branch, check out that branch and run `composer install` in the checkout. The examples below describe the code in this checkout.

## Quick start

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bufferpunk\Logmachine\LogMachine;
use Monolog\Level;

$logger = LogMachine::create([
    'level' => Level::Info,
    'log_file' => __DIR__ . '/logs/app.log',
    'error_file' => __DIR__ . '/logs/errors.log',
    'transport_error_file' => __DIR__ . '/logs/transport-error.log',
    'local' => ['color' => true, 'emoji' => true],
    'central' => ['user' => 'alice', 'module' => 'checkout'],
]);

$logger->info('Order {id} received', ['id' => 42]);
$logger->success('Payment completed', ['order_id' => 42]);
```

## Use a project configuration file

For console output alone, call `LogMachine::create()` without arguments. For reusable settings, Composer includes a [configuration template](config/logmachine.php) in the installed package. LogMachine only uses the template when you load it and pass the returned array to `create()`.

From the directory containing your application's `composer.json`, copy the template once. The `-n` flag preserves an existing configuration.

```bash
mkdir -p config
cp -n vendor/bufferpunk/logmachine/config/logmachine.php config/logmachine.php
```

Edit your project's `config/logmachine.php`. The sample writes to the console and stores log files under your project's `logs/` directory. Both remote transports are disabled by default. Keep customizations outside `vendor/` so Composer updates preserve them.

Load the file from a PHP entry point in the project root.

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bufferpunk\Logmachine\LogMachine;

$config = require __DIR__ . '/config/logmachine.php';
$logger = LogMachine::create($config);
$logger->info('Setup check');
```

With the sample paths, look for `Setup check` in `logs/logmachine.log`. If your entry point is `public/index.php`, use `dirname(__DIR__)` in place of `__DIR__` for both paths.

## Messages and context

Console and file output are text. The first example includes `Order 42 received` and the context `{"id":42}`. Placeholder substitution preserves the original context. Pass a throwable under `exception` to include diagnostic details.

```php
$logger->error('Order {id} failed', ['id' => 42, 'exception' => $exception]);
```

Both remote transports send structured data. HTTP posts the event as JSON. Socket.IO sends the same event under `data` in a `log` event with room and authentication metadata. A typical event looks like this.

```json
{
    "user": "alice",
    "module": "checkout",
    "level": "INFO",
    "timestamp": "2026-12-27T12:00:00.000+00:00",
    "message": "Order 42 received",
    "context": {"id": 42}
}
```

Remote exception details can include class, message, file, line and stack frames. Avoid putting credentials or sensitive data in messages, context or exceptions. `_success` is reserved internally.

## Local configuration

| Key | Default with an empty config | Behavior |
| --- | --- | --- |
| `channel` | `logmachine` | Monolog channel |
| `level` | `DEBUG` | Minimum for console, general file and both transports. Accepts a Monolog level, integer or level name such as `Level::Warning`, `300` or `'warning'`. |
| `log_file` | Off | General text log |
| `error_file` | Off | Errors and above, respecting a higher configured minimum |
| `transport_error_file` | Off | Independent diagnostic file for retry warnings and transport failures |
| `local.color` | `true` | ANSI console colors |
| `local.emoji` | `true` | Console emoji decorations |
| `central.default_format` | `false` | Selects the alternate CL Timing console layout only. The sample config enables it. |

The file formatter preserves caller spacing and Unicode. The standard Monolog levels are supported. `success()` uses INFO for filtering and displays and forwards SUCCESS. `warn()`, `danger()` and `infoColor()` use WARNING, ERROR and INFO respectively.

## Remote forwarding

Both transports are off by default. Choose one for normal use. **Enabling both sends each eligible event twice to the same room.** Server-side deduplication across transports is unverified.

```php
$config = require __DIR__ . '/config/logmachine.php';
$config['central']['room'] = 'checkout-team';
$config['central']['http_enabled'] = true;
// To use Socket.IO instead, leave http_enabled false and set websocket_enabled true.
$logger = LogMachine::create($config);
```

The API key needs **write access to the configured room**. A valid key can still receive HTTP 403 for a different room. Without an explicit room, the SDK lowercases `user_module`. Identical pairs share a room. The defaults use PHP's script owner and the working directory name.

Set `LM_AUTH_TOKEN` in the process environment or a local, untracked `.env` file. Token lookup checks `LM_AUTH_TOKEN`, then `lm_auth_token`, then `central.auth`. An explicit HTTP Authorization header overrides the generated bearer header. Existing process values take precedence over matching file values. The SDK reads the first matching `.env` once per process. Restart long-running workers after editing the file.

### Options inside `central`

| Key | Default | Purpose |
| --- | --- | --- |
| `url` | Sample uses `https://logmachine.org` | Required server base URL for forwarding |
| `http_enabled`, `websocket_enabled` | `false` | Enable each transport independently |
| `endpoint` | `/api/logs` | HTTP ingestion path |
| `health_endpoint` | `/api` | Relative GET path for `HttpTransport::testConnection()` |
| `socketio_path` | `api/socket.io` | Socket.IO handshake path |
| `reconnect_delay` | 1 second | Minimum wait before a later log can retry a failed socket connection |
| `timeout` | 30 seconds | HTTP request timeout and Socket.IO handshake/read timeout in seconds. Fractional values work. |
| `connect_timeout` | 10 seconds | Connection timeout in seconds. Guzzle's HTTP connect timeout requires its cURL handler. Socket connections use the smaller positive timeout. |
| `verify_ssl` | `true` | TLS verification for both transports. Use a trusted CA file path for a private CA. Keep verification enabled in production. |
| `user_agent` | `LogMachine-PHP/1.0` | HTTP and Socket.IO user agent |
| `headers` | `[]` | Additional request and handshake headers |

The default probe sends GET to the API root (`/api`) to check reachability. It does not verify database health, ingestion or room permissions. Set `central.health_endpoint` to a dedicated health route if your deployment provides one.

### Failures and retries

- Socket.IO reconnects and rejoins on the next eligible log after the delay. There is no background worker or replay of events missed while disconnected. Local logging continues.
- HTTP sends synchronously and makes one attempt by default (`http_retries` is 0). If you copied an earlier configuration, set the top-level `http_retries` to 0 or remove it to adopt the new default.
- Retries reuse the same body and `Idempotency-Key`. A receiver can store duplicate events if it accepts a request and the response arrives late. Enable retries only after verifying that your deployment deduplicates requests.
- When you opt in with a positive `http_retries` value, connection failures and HTTP 429, 500, 502, 503 and 504 can trigger retries. The initial `http_retry_delay` defaults to 1 second and doubles between retries. HTTP 401 and 403 end the attempt immediately.

## Development

Run the PHP tests with `composer install` followed by `composer test`. The integration suite also needs Node.js, npm and the OpenSSL CLI. It uses a loopback receiver and dummy credentials.

```bash
npm ci --prefix tests --ignore-scripts
LM_INTEGRATION=1 composer test
bash tests/check-package.sh
```

Keep tests in `tests/`. The interactive simulator remains on the `test` branch. Git archives use `.gitattributes` and Composer archives use `archive.exclude` to omit development files. Source checkouts retain the tests.
