<?php

declare(strict_types=1);

namespace Tests\Support\Identity;

use App\Core\Models\Result;
use App\Library\Identity\MusicTagIdentityRefiner;

/**
 * A refiner for a test of the scan's side files that holds no album, so the cue sheets of the
 * changed albums decide nothing and the test reads the side files alone.
 */
final class CueSheetsReadNothing extends MusicTagIdentityRefiner
{
    public function __construct() {}

    #[\Override]
    public function refineCueSheetTitles(array $mediaTitleIds): Result
    {
        return Result::successWithInt(0);
    }
}
