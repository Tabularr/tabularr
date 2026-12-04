<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\ServiceIconCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Tasks\Triggers\Trigger;

/**
 * The name and artwork of a trigger's source, which the Triggers list and the trigger wizard
 * both show. {@see Trigger::sourceLabel()} owns the name, because a settings import reads it too.
 */
final class TriggerSources
{
    public static function label(string $source): string
    {
        return Trigger::sourceLabel($source);
    }

    /** The source's logo key, or null for a script and for a type without a logo. */
    public static function logo(string $source): ?string
    {
        if ($source === Trigger::SOURCE_BAZARR) {
            return ServiceIconCatalog::hasLogo($source) ? ServiceIconCatalog::logo($source) : null;
        }

        return $source === Trigger::SOURCE_SCRIPT ? null : ConnectionTypes::find($source)?->logo;
    }
}
