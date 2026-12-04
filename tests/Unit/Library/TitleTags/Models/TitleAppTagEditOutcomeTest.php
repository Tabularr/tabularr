<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Models;

use App\Library\TitleTags\Models\AppTagWrite;
use App\Library\TitleTags\Models\AppTagWriteStatus;
use App\Library\TitleTags\Models\TitleAppTagEditOutcome;
use App\Library\TitleTags\Remote\RemoteTagOperation;
use PHPUnit\Framework\TestCase;

/** Pins when a save has problems and how its writes group by connection. */
final class TitleAppTagEditOutcomeTest extends TestCase
{
    public function testOnlyAWriteThatEndedAsChosenIsNoProblem(): void
    {
        $kept = new AppTagWrite(1, 'Sonarr', '5', 'anime', RemoteTagOperation::Add, AppTagWriteStatus::Kept);

        self::assertSame(
            [false, false, true, true],
            [
                (new TitleAppTagEditOutcome(10, [], 0))->hasProblems(),
                (new TitleAppTagEditOutcome(10, [$kept], 0))->hasProblems(),
                (new TitleAppTagEditOutcome(10, [$kept, $kept->withStatus(AppTagWriteStatus::UndoneByLink)], 0))->hasProblems(),
                (new TitleAppTagEditOutcome(10, [$kept->failed('Down.')], 0))->hasProblems(),
            ],
        );
    }

    public function testWritesGroupByConnectionAndBecomePlainValues(): void
    {
        $sonarr = new AppTagWrite(1, 'Sonarr', '5', 'anime', RemoteTagOperation::Add, AppTagWriteStatus::Kept);
        $plex = new AppTagWrite(2, 'Plex', 'Kids', 'Kids', RemoteTagOperation::Remove, AppTagWriteStatus::Kept);
        $outcome = new TitleAppTagEditOutcome(10, [$sonarr, $plex], 3);

        self::assertSame([[$plex], []], [$outcome->forConnection(2), $outcome->forConnection(9)]);
        self::assertSame(
            ['media_title_id' => 10, 'writes' => [$sonarr->toArray(), $plex->toArray()]],
            $outcome->toArray(),
        );
    }
}
