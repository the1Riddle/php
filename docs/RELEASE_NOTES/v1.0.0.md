# LogMachine PHP v1.0.0

LogMachine PHP’s first stable release brings local logging and optional remote forwarding to PHP 8.3.6+ applications using Monolog 3. Start with a single console logger, then add files or send events to a shared LogMachine room without changing your logging calls.

## Install or upgrade from `dev-main`

Once Packagist lists v1.0.0, run this command to install the package or switch an existing project to the stable 1.x series.

```bash
composer require "bufferpunk/logmachine:^1.0"
```

## Your first log

```php
<?php
require __DIR__ . '/vendor/autoload.php';

use Bufferpunk\Logmachine\LogMachine;

$logger = LogMachine::create();
$logger->info('Order {id} received', ['id' => 42]);
```

The console shows `Order 42 received` alongside `{"id":42}`. The default configuration writes only to stdout. No account or API key is required for local logging.

## Highlights

- **Structured context.** Message placeholders resolve without discarding their values. Pass a throwable under `exception` to include diagnostic details. Review context and exception contents before forwarding sensitive data.
- **Readable local output.** Control console colors and emoji independently. Plain text files preserve the original spacing and Unicode in messages. Configure separate files for general logs, errors and transport diagnostics.
- **Consistent filtering.** Set a minimum level using a Monolog enum, integer or level name. The error file always starts at ERROR or the configured minimum, whichever is higher.
- **Matching remote events.** HTTP and Socket.IO send the same event fields, including context, without terminal colors. Both report `success()` as SUCCESS and apply INFO-level filtering.
- **Connection recovery.** Socket.IO reconnects and rejoins the room on the next eligible log after the reconnect delay. Local logging continues during outages. Missed remote events are not replayed.

## Configuration changes for existing users

| Setting | What to check |
| --- | --- |
| `http_retries` | Defaults to `0`, so each HTTP event gets one attempt. Remove older explicit retry counts or set them to `0` to adopt this behavior. |
| `central.health_endpoint` | Defaults to `/api`. This checks API reachability only. Override it if your deployment provides a dedicated health route. |
| `central.websocket_enabled` | Use this key to enable Socket.IO. Leave HTTP disabled unless you intend to send each event over both transports. |
| `local.color` and `local.emoji` | Both default to `true`. Each controls only the console decorations added by the SDK. |
| `level` | The general log file now honors the same minimum as the console and remote transports. |

For remote forwarding, use an API key with write access to the target room. Set `LM_AUTH_TOKEN` in the process environment or an untracked `.env` file. Existing process values take precedence. Restart long-running workers after editing `.env`. Set `central.room` explicitly when separate deployments share the same user and module, since the generated room name is deterministic.

## Delivery limits

HTTP forwarding is synchronous. Opt-in retries reuse the same body and `Idempotency-Key`. The hosted service stored duplicate events during a retry test, so confirm that your receiver deduplicates requests before enabling retries.

The SDK sends context over both transports. During hosted testing, the records returned by the room API omitted the context field. Keep a local log file if you need those details for troubleshooting.

## Verification

The release candidate passed 17 tests with 146 assertions on PHP 8.4.29. Git and Composer archive checks confirmed that the distribution includes the runtime files and excludes the test suite and its Node.js dependencies.

[Package on Packagist](https://packagist.org/packages/bufferpunk/logmachine) · [LogMachine documentation](https://logmachine.org/docs)
