<?php

declare(strict_types=1);

namespace App\Auth;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;

/**
 * Reads the contents of a PHP session file without calling `unserialize()`.
 *
 * The file is in the format of the `php` serialize handler, which
 * {@see \App\Web\WebKernel::applySessionCookiePolicy()} pins: `name|value` repeated, where each
 * value is in `serialize()` syntax. Sessions in this app hold scalars and arrays alone, so an
 * object, a reference or any other token makes the whole file unreadable rather than guessed at.
 */
final class SessionDataDecoder
{
    /** Deeper nesting than any session this app writes, and a bound on the recursion. */
    private const int MAX_DEPTH = 32;

    private int $offset = 0;

    private readonly int $length;

    private function __construct(private readonly string $data)
    {
        $this->length = strlen($data);
    }

    /**
     * The session's variables by name. An empty string is an empty session.
     *
     * @return Result<array<string, mixed>>
     */
    public static function decode(string $data): Result
    {
        $decoder = new self($data);
        $values = $decoder->session();
        if ($values === null) {
            return Result::parsingFailure(
                sprintf('Session data is not in the php serialize format at byte %d of %d.', $decoder->offset, $decoder->length),
                LogLevel::Debug,
            )->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray($values, 'Session data decoded.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /** @return array<string, mixed>|null */
    private function session(): ?array
    {
        $values = [];
        while ($this->offset < $this->length) {
            $bar = strpos($this->data, '|', $this->offset);
            if ($bar === false || $bar === $this->offset) {
                return null;
            }

            $name = substr($this->data, $this->offset, $bar - $this->offset);
            $this->offset = $bar + 1;

            $value = null;
            if (!$this->value($value, 0)) {
                return null;
            }
            $values[$name] = $value;
        }

        return $values;
    }

    /**
     * Reads one value at the current offset into `$value` and moves past it.
     *
     * @param-out mixed $value
     */
    private function value(mixed &$value, int $depth): bool
    {
        if ($depth > self::MAX_DEPTH) {
            return false;
        }

        return match ($this->data[$this->offset] ?? '') {
            'N' => $this->null($value),
            'b' => $this->bool($value),
            'i' => $this->int($value),
            'd' => $this->float($value),
            's' => $this->string($value),
            'a' => $this->array($value, $depth),
            default => false,
        };
    }

    /** @param-out null $value */
    private function null(mixed &$value): bool
    {
        $value = null;

        return $this->token('/\GN;/') !== null;
    }

    /** @param-out bool $value */
    private function bool(mixed &$value): bool
    {
        $match = $this->token('/\Gb:([01]);/');
        $value = $match === '1';

        return $match !== null;
    }

    /** @param-out int $value */
    private function int(mixed &$value): bool
    {
        $match = $this->token('/\Gi:(-?\d{1,19});/');
        $value = (int) $match;

        return $match !== null && (string) $value === ltrim($match, '+');
    }

    /** @param-out float $value */
    private function float(mixed &$value): bool
    {
        $value = 0.0;
        $match = $this->token('/\Gd:(-?INF|NAN|-?\d+(?:\.\d+)?(?:E[+-]?\d+)?);/');
        if ($match === null) {
            return false;
        }

        $value = match ($match) {
            'INF' => INF,
            '-INF' => -INF,
            'NAN' => NAN,
            default => (float) $match,
        };

        return true;
    }

    /** @param-out string $value */
    private function string(mixed &$value): bool
    {
        $value = '';
        $length = $this->token('/\Gs:(\d{1,10}):"/');
        if ($length === null) {
            return false;
        }

        $start = $this->offset;
        $end = $start + (int) $length;
        if ($end + 2 > $this->length || substr($this->data, $end, 2) !== '";') {
            return false;
        }

        $value = substr($this->data, $start, (int) $length);
        $this->offset = $end + 2;

        return true;
    }

    /** @param-out array<int|string, mixed> $value */
    private function array(mixed &$value, int $depth): bool
    {
        $value = [];
        $count = $this->token('/\Ga:(\d{1,10}):\{/');
        if ($count === null) {
            return false;
        }

        for ($i = 0; $i < (int) $count; $i++) {
            $key = null;
            if (!$this->value($key, $depth + 1) || !(is_int($key) || is_string($key))) {
                return false;
            }

            $item = null;
            if (!$this->value($item, $depth + 1)) {
                return false;
            }
            $value[$key] = $item;
        }

        return $this->token('/\G\}/') !== null;
    }

    /**
     * Matches `$pattern` at the current offset and moves past it.
     *
     * @return string|null The first capture, an empty string for a pattern without one, or null on no match.
     */
    private function token(string $pattern): ?string
    {
        if (preg_match($pattern, $this->data, $match, 0, $this->offset) !== 1) {
            return null;
        }

        $this->offset += strlen($match[0]);

        return $match[1] ?? '';
    }
}
