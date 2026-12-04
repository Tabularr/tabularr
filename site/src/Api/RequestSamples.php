<?php

declare(strict_types=1);

namespace Site\Api;

/**
 * Writes an operation's request as a curl command and as a Python script.
 *
 * Every sample calls the app at `BASE_URL` with the token in `$TABULARR_TOKEN`, so a reader
 * changes one address and one variable to run it. The sample marks the host as a placeholder.
 */
final class RequestSamples
{
    /** The host name a sample calls, which the reader replaces with their server's. */
    public const string HOST = 'tabularr';

    public const string BASE_URL = 'http://' . self::HOST . ':7676/api/v1';

    /** `BASE_URL` with its host marked as a placeholder, as `Highlighter` reads one. */
    public const string SAMPLE_BASE_URL = 'http://[[' . self::HOST . ']]:7676/api/v1';

    /** The key a sample sends when the operation takes `Idempotency-Key`. */
    public const string IDEMPOTENCY_KEY = '6f1c2a9e';

    /** What the answer to a request holds, which decides how the Python sample reads it. */
    public const string ANSWER_DATA = 'data';
    public const string ANSWER_PAGE = 'page';
    public const string ANSWER_NONE = 'none';
    public const string ANSWER_FILE = 'file';

    /**
     * @param string $path The path below the base URL, with its query, as `x-example-path` gives it.
     * @param mixed $body The request body decoded with objects, or null for none.
     */
    public static function curl(string $method, string $path, bool $authorized, bool $idempotent, ?string $mediaType, mixed $body, string $answer): string
    {
        $url   = self::SAMPLE_BASE_URL . $path;
        $first = 'curl';
        if ($answer === self::ANSWER_FILE) {
            $first .= ' -OJ';
        }
        if ($method !== 'GET') {
            $first .= ' -X ' . $method;
        }
        $first .= ' ' . (str_contains($url, '?') ? '"' . $url . '"' : $url);

        $lines = [$first];
        if ($authorized) {
            $lines[] = '  -H "Authorization: Bearer $TABULARR_TOKEN"';
        }
        if ($idempotent) {
            $lines[] = '  -H "Idempotency-Key: ' . self::IDEMPOTENCY_KEY . '"';
        }
        if ($mediaType !== null && $body !== null) {
            $lines[] = '  -H "Content-Type: ' . $mediaType . '"';
            $json    = str_replace("\n", "\n  ", self::json($body));
            $lines[] = "  -d '" . str_replace("'", "'\\''", $json) . "'";
        }

        return implode(" \\\n", $lines);
    }

    /**
     * @param string $path The path below the base URL, with its query, as `x-example-path` gives it.
     * @param mixed $body The request body decoded with objects, or null for none.
     */
    public static function python(string $method, string $path, bool $authorized, bool $idempotent, mixed $body, string $answer): string
    {
        $parts = explode('?', $path, 2);
        $args  = [self::pyString(self::SAMPLE_BASE_URL . $parts[0])];

        $headers = [];
        if ($authorized) {
            $headers[] = '"Authorization": "Bearer " + os.environ["TABULARR_TOKEN"]';
        }
        if ($idempotent) {
            $headers[] = '"Idempotency-Key": ' . self::pyString(self::IDEMPOTENCY_KEY);
        }
        if ($headers !== []) {
            $args[] = "headers={\n" . implode('', array_map(static fn(string $h): string => '    ' . $h . ",\n", $headers)) . '}';
        }

        if (($parts[1] ?? '') !== '') {
            parse_str($parts[1], $query);
            $params = [];
            foreach ($query as $name => $value) {
                $params[] = self::pyString((string) $name) . ': ' . self::pyString(is_string($value) ? $value : '');
            }
            $args[] = 'params={' . implode(', ', $params) . '}';
        }
        if ($body !== null) {
            $args[] = 'json=' . self::pyValue($body, 0);
        }
        if ($answer === self::ANSWER_FILE) {
            $args[] = 'stream=True';
        }

        $function = 'requests.' . strtolower($method);
        $imports  = $authorized ? 'import os, requests' : 'import requests';
        $call     = count($args) === 1
            ? $function . '(' . $args[0] . ')'
            : $function . "(\n" . implode('', array_map(static fn(string $arg): string => self::indent($arg) . ",\n", $args)) . ')';

        return match ($answer) {
            self::ANSWER_FILE => $imports . ", shutil\n\nwith " . $call . " as answer:\n"
                . "    answer.raise_for_status()\n"
                . "    with open(\"download\", \"wb\") as file:\n"
                . '        shutil.copyfileobj(answer.raw, file)',
            self::ANSWER_NONE => $imports . "\n\n" . $call . '.raise_for_status()',
            self::ANSWER_PAGE => $imports . "\n\npage = " . $call . '.json()',
            default           => $imports . "\n\ndata = " . $call . '.json()["data"]',
        };
    }

    /**
     * A JSON value pretty printed with two spaces, as the examples are shown. A list of
     * scalars stays on one line.
     */
    public static function json(mixed $value, int $depth = 0): string
    {
        $pad = str_repeat('  ', $depth + 1);
        $end = str_repeat('  ', $depth);
        if ($value instanceof \stdClass) {
            $items = get_object_vars($value);
            if ($items === []) {
                return '{}';
            }
            $lines = [];
            foreach ($items as $key => $item) {
                $lines[] = $pad . self::scalar((string) $key) . ': ' . self::json($item, $depth + 1);
            }

            return "{\n" . implode(",\n", $lines) . "\n" . $end . '}';
        }
        if (is_array($value)) {
            $scalars = array_filter($value, static fn(mixed $item): bool => !is_array($item) && !$item instanceof \stdClass);
            if (count($scalars) === count($value)) {
                return '[' . implode(', ', array_map(self::scalar(...), $value)) . ']';
            }
            $lines = array_map(static fn(mixed $item): string => $pad . self::json($item, $depth + 1), $value);

            return "[\n" . implode(",\n", $lines) . "\n" . $end . ']';
        }

        return self::scalar($value);
    }

    private static function scalar(mixed $value): string
    {
        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function indent(string $text): string
    {
        return '    ' . str_replace("\n", "\n    ", $text);
    }

    /** A JSON value as a Python literal. A list of scalars stays on one line. */
    private static function pyValue(mixed $value, int $depth): string
    {
        $pad = str_repeat('    ', $depth + 1);
        $end = str_repeat('    ', $depth);
        if ($value instanceof \stdClass) {
            $items = get_object_vars($value);
            if ($items === []) {
                return '{}';
            }
            $lines = [];
            foreach ($items as $key => $item) {
                $lines[] = $pad . self::pyString((string) $key) . ': ' . self::pyValue($item, $depth + 1) . ',';
            }

            return "{\n" . implode("\n", $lines) . "\n" . $end . '}';
        }
        if (is_array($value)) {
            $scalars = array_filter($value, static fn(mixed $item): bool => !is_array($item) && !$item instanceof \stdClass);
            if (count($scalars) === count($value)) {
                return '[' . implode(', ', array_map(static fn(mixed $item): string => self::pyValue($item, $depth), $value)) . ']';
            }
            $lines = array_map(static fn(mixed $item): string => $pad . self::pyValue($item, $depth + 1) . ',', $value);

            return "[\n" . implode("\n", $lines) . "\n" . $end . ']';
        }

        return match (true) {
            $value === true  => 'True',
            $value === false => 'False',
            $value === null  => 'None',
            is_string($value) => self::pyString($value),
            default => (string) json_encode($value, JSON_PRESERVE_ZERO_FRACTION),
        };
    }

    private static function pyString(string $text): string
    {
        return (string) json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
