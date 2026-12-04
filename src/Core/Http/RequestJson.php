<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Config\SettingsRegistry;
use App\Core\Utils\Json;
use App\Core\Utils\NulByteSweep;

/**
 * Decodes JSON that a request carries inside a form field, a query parameter, or a pasted file,
 * under the limits that hold for a request body.
 *
 * The body itself passed its limits when the kernel read it, but a field of that body can hold
 * JSON of its own, which is decoded a second time by the route that reads it. That second decode
 * needs memory and time of its own, so it is held to the same two limits: it decodes only when
 * this process has the memory for it, by {@see RequestBodyMemory}, and when no object in it has
 * more than {@see SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS} members, by
 * {@see RequestBodyMembers}. A value past either limit is not decoded, and the caller handles it
 * as JSON it cannot read, with the sentence in `$error`. docs/SECURITY.md "Request bodies" holds
 * the rule, and `RequestInputMustUseRequestJsonRule` keeps every decode of request input here.
 *
 * JSON can write a NUL byte as `\u0000`, which no typed read of the field sees, so each decode
 * here leaves out every text that holds the byte, as docs/PATHS.md "Names with a NUL byte" says,
 * and {@see InputNulByteRefusals} holds the refusals for the kernel to log. Every Import from File,
 * a settings file among them, reaches its JSON through here.
 */
final class RequestJson
{
    /**
     * Decodes any JSON root as {@see Json::decodeValue()} does, or returns null with the reason in
     * `$error`.
     *
     * `$keepNulBytes` keeps a text with a NUL byte, for a caller that refuses such a text itself
     * with a reason of its own, as the rename edit list refuses an edit whose insert holds one
     * with the sentence the page's script gives too. Leaving the text out would change what such
     * a value means, because a field left out takes its default. `InputNulByteIntakeTest` lists
     * every caller that keeps it.
     */
    public static function decodeValue(string $value, ?string &$error, bool $associative = true, int $depth = 512, bool $keepNulBytes = false): mixed
    {
        $error = self::refusal($value);
        if ($error !== null) {
            return null;
        }
        $decoded = Json::decodeValue($value, $error, $associative, $depth);

        return $keepNulBytes ? $decoded : self::swept($value, $decoded);
    }

    /** Decodes what {@see Json::encodeStored()} wrote, as {@see Json::decodeStored()} does, or returns null with the reason in `$error`. */
    public static function decodeStored(string $value, ?string &$error): mixed
    {
        $error = self::refusal($value);

        return $error === null ? self::swept($value, Json::decodeStored($value, $error)) : null;
    }

    /** @return array<mixed> The array the value holds, or an empty one when it holds none or is past a limit. */
    public static function decodeArrayOrEmpty(string $value): array
    {
        $decoded = self::decodeValue($value, $error);

        return is_array($decoded) ? $decoded : [];
    }

    /** @return array<string, mixed> The object the value holds, or an empty one when it holds none or is past a limit. */
    public static function decodeObjectOrEmpty(string $value): array
    {
        if (self::refusal($value) !== null) {
            return [];
        }
        $swept = self::swept($value, Json::decodeObjectOrEmpty($value));

        /** @var array<string, mixed> */
        return is_array($swept) ? $swept : [];
    }

    /**
     * The decoded value with every text that holds a NUL byte left out, as {@see NulByteSweep}
     * leaves them out, and the refusals held for the kernel to log. JSON writes the byte as
     * `\u0000`, so a value whose text holds no such escape is not walked.
     */
    private static function swept(string $value, mixed $decoded): mixed
    {
        if (!str_contains($value, '\u0000')) {
            return $decoded;
        }
        $sweep = NulByteSweep::of($decoded, 'A value in JSON a request carried');
        InputNulByteRefusals::hold($sweep);

        return $sweep->value;
    }

    /** Why the value is not decoded, or null when it is within both limits. */
    private static function refusal(string $value): ?string
    {
        if (!RequestBodyMemory::fits(RequestBodyMemory::forJson($value))) {
            return 'The value needs more memory to read than Tabularr has left, so it was not read.';
        }
        if (RequestBodyMembers::jsonExceeds($value, SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS)) {
            return sprintf(
                'An object in the value has more than %s members, the most Tabularr reads in one object, so it was not read.',
                number_format(SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS),
            );
        }

        return null;
    }
}
