<?php

declare(strict_types=1);

namespace Site\Fixture;

/**
 * Website code reports a caught error as a value, because the site has no logger.
 */
final class SiteCatch
{
    public function swallowedInSite(): ?string
    {
        try {
            return (string) json_decode('{', flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
    }
}
