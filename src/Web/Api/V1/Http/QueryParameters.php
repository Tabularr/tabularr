<?php

declare(strict_types=1);

namespace App\Web\Api\V1\Http;

use App\Web\Http\Request;

/**
 * Refuses a v1 query parameter the endpoint does not take, or cannot read as one value, so a
 * misspelled or empty filter is reported rather than ignored. See docs/API.md "Names and values".
 */
final class QueryParameters
{
    /** The paging parameters every collection takes. A collection that counts cheaply adds `includeTotal`. */
    public const array PAGING = ['limit', 'cursor'];

    /** The parameters an empty value means nothing in. An empty filter would list everything instead. */
    private const array MAY_BE_EMPTY = [...self::PAGING, 'includeTotal', 'sort', 'include'];

    /** @param list<string> $allowed */
    public static function refuseUnknown(Request $request, array $allowed): ?Problem
    {
        foreach ($request->getQueryParams() as $name => $value) {
            $name = (string) $name;
            if (!in_array($name, $allowed, true)) {
                $accepted = $allowed === [] ? 'no query parameters' : implode(', ', $allowed);
                return Problem::invalidField($name, 'unknown_parameter', sprintf('%s is not a parameter of this endpoint, which takes %s.', $name, $accepted));
            }
            if (is_array($value) || in_array($name, $request->repeatedQueryNames(), true)) {
                return Problem::invalidField($name, 'invalid', sprintf('%s takes one value and is named once.', $name));
            }
            if ($value === '' && !in_array($name, self::MAY_BE_EMPTY, true)) {
                return Problem::invalidField($name, 'empty', sprintf('%s has no value. Leave it out instead.', $name));
            }
        }

        return null;
    }

    /** A filter that names a row id, or the problem that says it is not one. */
    public static function positiveInt(Request $request, string $name): int|Problem|null
    {
        $raw = $request->getStringQueryOrNull($name);
        if ($raw === null) {
            return null;
        }
        if (preg_match('/^[1-9][0-9]{0,17}$/', $raw) !== 1) {
            return Problem::invalidField($name, 'invalid', sprintf('%s is a whole number above zero.', $name));
        }

        return (int) $raw;
    }

    /**
     * A filter that takes one value from a list, or the problem that names the list.
     *
     * @param non-empty-list<string> $values
     */
    public static function oneOf(Request $request, string $name, array $values): string|Problem|null
    {
        $raw = $request->getStringQueryOrNull($name);
        if ($raw === null) {
            return null;
        }
        if (!in_array($raw, $values, true)) {
            return Problem::invalidField($name, 'invalid', sprintf('%s takes %s.', $name, implode(', ', $values)));
        }

        return $raw;
    }

    /** A filter that takes `true` or `false`. */
    public static function bool(Request $request, string $name): bool|Problem|null
    {
        $raw = self::oneOf($request, $name, ['true', 'false']);

        return is_string($raw) ? $raw === 'true' : $raw;
    }

    /**
     * A filter that takes an RFC 3339 instant, as the naive UTC text the database stores.
     */
    public static function instant(Request $request, string $name): string|Problem|null
    {
        $raw = $request->getStringQueryOrNull($name);
        if ($raw === null) {
            return null;
        }
        $instant = Timestamp::parse($raw);
        if ($instant === null) {
            return Problem::invalidField($name, 'invalid', sprintf('%s is an RFC 3339 instant, such as 2026-10-31T12:00:00Z.', $name));
        }

        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
