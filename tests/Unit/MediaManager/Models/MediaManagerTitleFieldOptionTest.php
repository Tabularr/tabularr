<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleFieldOption;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleFieldOptionTest extends TestCase
{
    public function testItCarriesTheValueAndTheLabel(): void
    {
        $option = new MediaManagerTitleFieldOption('inCinemas', 'In cinemas');

        self::assertSame('inCinemas', $option->value);
        self::assertSame('In cinemas', $option->label);
    }
}
