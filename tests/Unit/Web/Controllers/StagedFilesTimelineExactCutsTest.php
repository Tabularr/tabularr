<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Controllers;

use App\Web\Controllers\StagedFilesController;
use App\Web\Http\Request;
use PHPUnit\Framework\TestCase;

/** The Exact Cuts switch a timeline post carries, which Apply sends as the dialog set it. */
final class StagedFilesTimelineExactCutsTest extends TestCase
{
    public function testThePostCarriesTheSwitchOrNothing(): void
    {
        $read = new \ReflectionMethod(StagedFilesController::class, 'exactCuts');

        self::assertTrue($read->invoke(null, new Request('POST', '/ui/timeline/staged/4', [], [], ['cuts_ms' => [1000], 'exact_cuts' => true])));
        self::assertFalse($read->invoke(null, new Request('POST', '/ui/timeline/staged/4', [], [], ['cuts_ms' => [1000], 'exact_cuts' => false])));
        self::assertNull($read->invoke(null, new Request('POST', '/ui/timeline/staged/4', [], [], ['cuts_ms' => [1000]])));
    }
}
