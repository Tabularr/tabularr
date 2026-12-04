<?php

declare(strict_types=1);

namespace App\Web\Http;

use App\Core\Utils\Cast;

/**
 * A checkbox's posted value, read as a value rather than as presence.
 *
 * An unchecked checkbox posts nothing, so `$body['x'] ?? true` reads a user who unchecked it
 * and a client that never heard of it as the same thing, and answers both with the on state.
 * Where the form posts a hidden `0` of the same name the key is always present and this
 * parses it, and `$default` covers the caller that predates the field.
 */
final class CheckboxValue
{
    public static function from(mixed $raw, bool $default): bool
    {
        if ($raw === null) {
            return $default;
        }

        return in_array(strtolower(trim(Cast::toString($raw))), ['1', 'true', 'yes', 'on'], true);
    }
}
