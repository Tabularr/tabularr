<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Rename;

use App\Tasks\User\Rename\TitleFolderPlan;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A kept folder's reason is a clause that each sentence showing it ends with its own period. */
final class TitleFolderPlanTest extends TestCase
{
    /** @return array<string, array{string, string}> */
    public static function reasons(): array
    {
        return [
            'a message that ends with a period'    => ['Main did not move it: Could not read the command queue of Main.', 'Main did not move it: Could not read the command queue of Main'],
            'a clause with no period'              => ['no Sonarr or Radarr holds its title', 'no Sonarr or Radarr holds its title'],
            'a cut name that ends with three dots' => ['it would take the name A Journey...', 'it would take the name A Journey...'],
        ];
    }

    #[DataProvider('reasons')]
    public function testAReasonLosesTheOnePeriodThatEndsIt(string $reason, string $kept): void
    {
        self::assertSame($kept, TitleFolderPlan::kept('/media/Show', $reason)->reason);
        self::assertSame($kept, new TitleFolderPlan('/media/Show', TitleFolderPlan::PLANNED, 'Sh...')->keptBecause($reason)->reason);
    }
}
