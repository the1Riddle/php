<?php
namespace Bufferpunk\Logmachine;

use Bufferpunk\Logmachine\ColorLogger;
use Bufferpunk\Logmachine\Formatters\ColoredLineFormatter;
use Bufferpunk\Logmachine\Formatters\PlainLineFormatter;
use Bufferpunk\Logmachine\Transports\HttpTransport;
use Bufferpunk\Logmachine\Transports\WebSocketTransport;
use Monolog\Handler\StreamHandler;
use Monolog\Formatter\LineFormatter;
use Monolog\Logger;
use Monolog\Level;
use Monolog\Processor\PsrLogMessageProcessor;
use Monolog\LogRecord;

class LogMachine
{
    public static function create(array $config = []): ColorLogger
    {
        self::loadEnv();
        $logger = new ColorLogger($config['channel'] ?? 'logmachine');

        $level = Logger::toMonologLevel($config['level'] ?? Level::Debug);
        $emoji = $config['local']['emoji'] ?? true;
        $terminalOutput = "%extra.datetime_colored%%extra.level_colored% %message% %context%\n" .
                          "➢ Log provided by: %extra.user%@%extra.module%\n";
        if (($config['central']['default_format'] ?? false) === true) {
            $terminalOutput = "(%extra.user% @ %extra.module%) " . ($emoji ? "🤌 " : "") .
                "CL Timing: %extra.datetime_colored%\n%extra.level_colored% %message% %context%\n" .
                ($emoji ? " 🏁\n" : "");
        }
        $terminalFormatter = new ColoredLineFormatter($terminalOutput, "Y-m-d H:i:s T", true, true);
        $terminalFormatter->setDecorations($config['local']['color'] ?? true, $emoji);

        // === File (plain) formatter  – no terminal decorations
        $plainOutput = "%extra.datetime_colored%%extra.level_colored% %message% %context%\n" .
                       "> Log provided by: %extra.user%@%extra.module%\n";

        $plainFormatter = new PlainLineFormatter(
            $plainOutput,
            "Y-m-d H:i:s T",
            true,
            true
        );

        // === Stream to stdout
        $stdout = new StreamHandler('php://stdout', $level);
        $stdout->setFormatter($terminalFormatter);
        $logger->pushHandler($stdout);

        // === File logs (plain text)
        if (!empty($config['log_file'])) {
            $fileHandler = new StreamHandler($config['log_file'], $level);
            $fileHandler->setFormatter($plainFormatter);
            $logger->pushHandler($fileHandler);
        }

        // === Error logs (plain text)
        if (!empty($config['error_file'])) {
            $errorHandler = new StreamHandler($config['error_file'], max($level->value, Level::Error->value));
            $errorHandler->setFormatter($plainFormatter);
            $logger->pushHandler($errorHandler);
        }

        // === Optional fallback logger for transport errors
        $fallbackLogger = null;
        if (!empty($config['transport_error_file'])) {
            $fallbackLogger = new Logger('transport_errors');
            $fallbackLogger->pushProcessor(new PsrLogMessageProcessor());
            $fallbackHandler = new StreamHandler($config['transport_error_file'], Level::Warning);
            $fallbackHandler->setFormatter(new LineFormatter(null, null, true, true));
            $fallbackLogger->pushHandler($fallbackHandler);
        }

        $central = $config['central'] ?? [];
        if (empty($central['room'])) {
            [$user, $module] = self::resolveUserAndModule($config);
            $central['room'] = strtolower($user . '_' . $module);
        }
        if (($central['http_enabled'] ?? false) === true) {
            $logger->pushHandler(new HttpTransport(
                null, $central, $level, true, $fallbackLogger,
                (int) ($config['http_retries'] ?? 0),
                (int) ($config['http_retry_delay'] ?? 1)
            ));
        }
        if (($central['websocket_enabled'] ?? false) === true) {
            $logger->pushHandler(new WebSocketTransport(null, $central, $level, true, $fallbackLogger));
        }

        $logger->pushProcessor(new PsrLogMessageProcessor());

        // === Context enrichment
        $logger->pushProcessor(function (LogRecord $record) use ($config) {
            return self::enrichContext($record, $config);
        });

        return $logger;
    }

    public static function enrichContext(LogRecord $record, array $config = []): LogRecord
    {
        [$user, $module] = self::resolveUserAndModule($config);
        return $record->with(extra: array_merge($record->extra, compact('user', 'module')));
    }

    private static function resolveUserAndModule(array $config): array
    {
        return [
            $config['central']['user'] ?? $config['user'] ?? get_current_user(),
            $config['central']['module'] ?? $config['module'] ?? basename(getcwd()),
        ];
    }

    /** Legacy text parser. Transports now use structured records directly. */
    public static function parseLog(string $logText, string $defaultUser, string $defaultModule): ?array
    {
        $logText = trim($logText);
        $logText = preg_replace('/\x1b\[[0-9;]*m/', '', $logText); // remove ANSI codes
        $logText = str_replace("\xf0\x9f\x8f\x81", '', $logText);   // remove 🏁 emoji

        // Attempt to parse structured log
        if (!preg_match('/\((.*?) @ (.*?)\) ⧗ CL Timing: \[ (.*?) \]/', $logText, $matches)) {
            return [
                'user'      => $defaultUser,
                'module'    => $defaultModule,
                'level'     => 'INFO',
                'timestamp' => date(\DateTimeInterface::RFC3339),
                'message'   => $logText
            ];
        }

        [$full, $user, $module, $timestamp] = $matches;
        $lines = explode("\n", $logText);
        $levelLine = $lines[1] ?? '';

        if (!preg_match('/\[\s?(\w+)\s?\]\s?(.*)/', $levelLine, $levelMatches)) {
            return [
                'user'      => $user,
                'module'    => $module,
                'level'     => 'INFO',
                'timestamp' => $timestamp,
                'message'   => $logText
            ];
        }

        [$_, $level, $message] = $levelMatches;

        return [
            "user"      => $user,
            "module"    => $module,
            "level"     => trim($level),
            "timestamp" => $timestamp,
            "message"   => trim($message)
        ];
    }

    private static function loadEnv(): void
    {
        if (getenv('LM_ENV_LOADED') === 'true') {
            return;
        }
        try {
            $paths = [
                getcwd() . '/.env',
                dirname(__DIR__, 2) . '/.env',
                dirname(__DIR__, 4) . '/.env'
            ];
            foreach ($paths as $path) {
                if ($path && file_exists($path)) {
                    $content = file_get_contents($path);
                    if ($content !== false) {
                        $lines = explode("\n", trim($content));
                        foreach ($lines as $line) {
                            $line = trim($line);
                            if (empty($line) || strpos($line, '#') === 0) {
                                continue;
                            }
                            if (strpos($line, '=') !== false) {
                                list($key, $value) = explode('=', $line, 2);
                                $key = trim($key);
                                $value = trim($value);
                                if (preg_match('/^([\'"])(.*)\1$/', $value, $matches)) {
                                    $value = $matches[2];
                                }
                                if (getenv($key) === false) {
                                    putenv("{$key}={$value}");
                                }
                                $effective = getenv($key);
                                $_ENV[$key] = $_SERVER[$key] = $effective !== false ? $effective : $value;
                            }
                        }
                    }
                    break;
                }
            }
            putenv('LM_ENV_LOADED=true');
        } catch (\Throwable $e) {
            putenv('LM_ENV_LOADED=false');
        }
    }
}
