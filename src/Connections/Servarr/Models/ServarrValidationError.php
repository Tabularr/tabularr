<?php

declare(strict_types=1);

namespace App\Connections\Servarr\Models;

use App\Core\Utils\Cast;
use App\Core\Utils\Json;

/**
 * One field a Sonarr or Radarr `400` refused, keyed by the record key in camel case.
 *
 * A rule failure answers a list of `{propertyName, errorMessage}`, with `QualityProfileId` in
 * Pascal case. A value that does not convert answers a problem details object whose `errors`
 * map `$.seriesType` to messages that name .NET types. See MEDIA_MANAGER_TITLE_EDIT.md "Save".
 */
final readonly class ServarrValidationError
{
    /** The message for a value the app could not convert, whose own message names a .NET type. */
    public const string UNCONVERTIBLE_MESSAGE = 'The media manager does not accept this value.';

    public function __construct(
        public string $field,
        public string $message,
    ) {}

    /**
     * Every refused field a `400` body names, or none when the body has neither shape.
     *
     * @return list<self>
     */
    public static function listFromBody(string $body): array
    {
        $value = Json::decodeArrayOrEmpty($body);
        if (array_is_list($value)) {
            return self::fromRuleFailures($value);
        }

        return is_array($value['errors'] ?? null) ? self::fromProblemDetails($value['errors']) : [];
    }

    /**
     * @param list<mixed> $failures
     * @return list<self>
     */
    private static function fromRuleFailures(array $failures): array
    {
        $errors = [];
        foreach ($failures as $failure) {
            if (!is_array($failure)) {
                continue;
            }
            $message = trim(Cast::toString($failure['errorMessage'] ?? ''));
            if ($message === '') {
                continue;
            }
            $errors[] = new self(lcfirst(trim(Cast::toString($failure['propertyName'] ?? ''))), $message);
        }

        return $errors;
    }

    /**
     * @param array<mixed> $fields
     * @return list<self>
     */
    private static function fromProblemDetails(array $fields): array
    {
        $errors = [];
        foreach (array_keys($fields) as $path) {
            $field = preg_replace('/^\$\.?/', '', (string) $path) ?? '';
            $errors[] = new self(lcfirst(trim($field)), self::UNCONVERTIBLE_MESSAGE);
        }

        return $errors;
    }
}
