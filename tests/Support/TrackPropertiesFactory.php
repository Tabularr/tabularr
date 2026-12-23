<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Models\Result;
use App\MediaProcessing\Pipeline\Services\MatroskaTrackProperties;
use PHPUnit\Framework\TestCase;

/** Supplies the service that gives a copy its tracks' properties back, for tests of what is copied. */
final class TrackPropertiesFactory extends TestCase
{
    /** One that leaves every copy as it is. */
    public static function none(): MatroskaTrackProperties
    {
        $properties = self::createStub(MatroskaTrackProperties::class);
        $properties->method('restore')->willReturn(Result::success());

        return $properties;
    }
}
