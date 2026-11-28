<?php

declare(strict_types=1);

namespace App\Log;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Rails' filter_parameters for the logs (config/application.rb: :password, /\Akey\z/): the value of the key,
 * api_key, token (and _token) and *password* query parameters is replaced by [FILTERED] in the message, the
 * context and the extra data of every record (request_uri, uri, url, referer...). The feed and API keys travel
 * in the query string (/issues.atom?key=..., /account/activate?token=...), and the prod fingers_crossed handler
 * writes the whole buffer of debug records, the matched routes with their URIs included, when an error occurs.
 * Registered on every channel (ProcessorInterface is autoconfigured as monolog.processor).
 */
final class SensitiveParametersProcessor implements ProcessorInterface
{
    public const string FILTERED = '[FILTERED]';

    /** Filtered parameter names (Rails filters any name containing "password", like user[password]) */
    public const array NAMES = ['key', 'api_key', 'token', '_token'];

    /** name=value of a parameter: the name starts the text or follows a separator (linear, no backtracking) */
    private const string PATTERN = '/(^|[?&;\s"\'(,])([\w\[\]%.-]+)=([^&;#\s"\'<>]*)/';

    private const int MAX_DEPTH = 5;

    public function __invoke(LogRecord $record): LogRecord
    {
        $message = self::redact($record->message);
        $context = self::redactArray($record->context);
        $extra = self::redactArray($record->extra);
        if ($message === $record->message && $context === $record->context && $extra === $record->extra) {
            return $record;
        }

        return $record->with(message: $message, context: $context, extra: $extra);
    }

    public static function redact(string $text): string
    {
        if (!str_contains($text, '=')) {
            return $text;
        }

        return preg_replace_callback(self::PATTERN, static function (array $m): string {
            $name = strtolower($m[2]);

            return \in_array($name, self::NAMES, true) || str_contains($name, 'password') ? $m[1].$m[2].'='.self::FILTERED : $m[0];
        }, $text) ?? $text;
    }

    /**
     * @param array<array-key, mixed> $data
     *
     * @return array<array-key, mixed>
     */
    private static function redactArray(array $data, int $depth = 0): array
    {
        foreach ($data as $k => $v) {
            if (\is_string($v)) {
                $data[$k] = self::redact($v);
            } elseif (\is_array($v) && $depth < self::MAX_DEPTH) {
                $data[$k] = self::redactArray($v, $depth + 1);
            }
        }

        return $data;
    }
}
