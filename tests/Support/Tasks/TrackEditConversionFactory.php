<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Library\Extensions\ExtensionGroupDefaults;
use App\Library\Extensions\ExtensionGroups;
use App\Tasks\TrackEdit\TrackEditConversion;

/** A {@see TrackEditConversion} over the extension groups a new installation has. */
final class TrackEditConversionFactory
{
    public static function create(): TrackEditConversion
    {
        return new TrackEditConversion(new class implements ExtensionGroups {
            public function getMergedGroups(): array
            {
                return ExtensionGroupDefaults::merge([]);
            }
        });
    }
}
