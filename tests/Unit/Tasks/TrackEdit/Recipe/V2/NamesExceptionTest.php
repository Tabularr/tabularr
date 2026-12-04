<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Recipe\V2;

use App\Tasks\TrackEdit\Recipe\V2\NamesException;
use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use PHPUnit\Framework\TestCase;

final class NamesExceptionTest extends TestCase
{
    public function testStoresTheRoleAsItsFlagName(): void
    {
        self::assertSame(
            ['role' => 'hearing_impaired', 'template' => '{language_name} CC'],
            (new NamesException(NamesRole::Sdh, '{language_name} CC'))->toArray(),
        );
    }
}
