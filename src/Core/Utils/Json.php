<?php

declare(strict_types=1);

namespace App\Core\Utils;

final class Json
{
    /** Encodes any JSON value, or returns null when PHP cannot encode it, so the caller decides what a failure shows. */
    public static function encodeValue(mixed $value, int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): ?string
    {
        $encoded = json_encode($value, $flags);
        return is_string($encoded) ? $encoded : null;
    }

    /**
     * Encodes display text with invalid UTF-8 replaced by U+FFFD, or returns null for INF or recursion.
     *
     * Only text that is shown and never matched against the filesystem takes this encoder.
     */
    public static function encodeDisplayValue(mixed $value): ?string
    {
        return self::encodeValue($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Encodes a value the app stores or hands to its own child, and keeps the bytes of a string that is not UTF-8.
     *
     * A file name on Linux can hold any bytes. JSON has no form for them, so they stand in the
     * document as they are, as they do in a path column, and SQLite's JSON functions read them
     * back unchanged. Only {@see decodeStored()} reads such a document, so nothing outside the
     * app is sent one. Null is INF or recursion.
     */
    public static function encodeStored(mixed $value, int $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE): ?string
    {
        $encoded = self::encodeValue($value, $flags);
        if ($encoded !== null || json_last_error() !== JSON_ERROR_UTF8) {
            return $encoded;
        }
        // Each byte as a Latin-1 character is text JSON can hold, and reading the document back as Latin-1 gives the bytes.
        $characters = self::mapStrings($value, static fn(string $text): string => mb_convert_encoding($text, 'UTF-8', 'ISO-8859-1'));
        $encoded = self::encodeValue($characters, $flags | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);

        return $encoded === null ? null : mb_convert_encoding($encoded, 'ISO-8859-1', 'UTF-8');
    }

    /** Decodes what {@see encodeStored()} wrote, or any JSON, or returns null with error text. */
    public static function decodeStored(string $value, ?string &$error, bool $associative = true): mixed
    {
        $decoded = self::decodeValue($value, $error, $associative);
        if ($error === null || json_last_error() !== JSON_ERROR_UTF8) {
            return $decoded;
        }
        $decoded = self::decodeValue(mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1'), $error, $associative);

        return $error !== null ? null : self::mapStrings($decoded, self::latin1Bytes(...));
    }

    /** @return array<mixed> The array {@see decodeStored()} reads, or an empty one. */
    public static function decodeStoredArrayOrEmpty(string $value): array
    {
        $decoded = self::decodeStored($value, $error);

        return is_array($decoded) ? $decoded : [];
    }

    /** The bytes a string of Latin-1 characters stands for. A character past them came from an escape and stays. */
    private static function latin1Bytes(string $text): string
    {
        return preg_replace_callback(
            '/[^\x00-\x7F]/u',
            static fn(array $match): string => mb_ord($match[0], 'UTF-8') <= 0xFF ? chr(mb_ord($match[0], 'UTF-8') & 0xFF) : $match[0],
            $text,
        ) ?? $text;
    }

    /**
     * The value with every string in it, keys included, passed through `$map`.
     *
     * @param \Closure(string): string $map
     */
    private static function mapStrings(mixed $value, \Closure $map): mixed
    {
        if (is_string($value)) {
            return $map($value);
        }
        if ($value instanceof \stdClass) {
            return (object) self::mapStrings((array) $value, $map);
        }
        if (!is_array($value)) {
            return $value;
        }
        $mapped = [];
        foreach ($value as $key => $entry) {
            $mapped[is_string($key) ? $map($key) : $key] = self::mapStrings($entry, $map);
        }

        return $mapped;
    }

    /** Drops a leading UTF-8 BOM, which some editors write and `json_decode` refuses. */
    public static function withoutBom(string $json): string
    {
        return str_starts_with($json, "\xEF\xBB\xBF") ? substr($json, 3) : $json;
    }

    /** Decodes any JSON root, or returns null with error text when decoding fails. */
    public static function decodeValue(string $value, ?string &$error, bool $associative = true, int $depth = 512, int $flags = 0): mixed
    {
        $error = null;
        if ($depth < 1 || $depth > 2147483647) {
            $error = 'JSON depth must be between 1 and 2147483647.';
            return null;
        }
        $decoded = json_decode($value, $associative, $depth, $flags & ~JSON_THROW_ON_ERROR);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $error = json_last_error_msg();
            return null;
        }
        return $decoded;
    }

    /** @return array<mixed> */
    public static function decodeArrayOrEmpty(string $value): array
    {
        $decoded = self::decodeValue($value, $error);
        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed> */
    public static function decodeObjectOrEmpty(string $value): array
    {
        $decoded = self::decodeValue($value, $error);
        if (!is_array($decoded)) {
            return [];
        }

        foreach (array_keys($decoded) as $key) {
            if (!is_string($key)) {
                return [];
            }
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /** Returns true if the string is syntactically valid JSON. */
    public static function isValid(string $value): bool
    {
        return json_validate($value);
    }
}
