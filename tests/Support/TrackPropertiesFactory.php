<?php

declare(strict_types=1);

namespace Tests\Support;

use App\MediaProcessing\Pipeline\Services\MatroskaTrackProperties;
use PHPUnit\Framework\TestCase;

/** Supplies the service that gives a copy its tracks' properties back, for tests of what is copied. */
final class TrackPropertiesFactory extends TestCase
{
    /** One that leaves every copy as it is. */
    public static function none(): MatroskaTrackProperties
    {
        return self::createStub(MatroskaTrackProperties::class);
    }
}
