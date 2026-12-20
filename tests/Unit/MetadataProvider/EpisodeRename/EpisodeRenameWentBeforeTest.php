<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeRename;

use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenameState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A run that stops between two versions of an episode leaves them on two numbers. The one that went
 * first is known by the episode its line came from, so the next run takes the other after it.
 */
#[CoversClass(EpisodeRenameFile::class)]
final class EpisodeRenameWentBeforeTest extends TestCase
{
    public function testTheVersionThatWentFirstIsKnownByTheEpisodeItCameFrom(): void
    {
        $left = new EpisodeRenameFile(2, '/tv/Show/S02E01 2160p.mkv', 2, [1], [21], EpisodeRenameState::Rename, 1, [3]);

        self::assertTrue($this->settled([21])->wentBefore($left));
        self::assertFalse($this->settled([])->wentBefore($left), 'A file that never moved is another episode.');
        self::assertFalse($this->settled([21, 22])->wentBefore($left), 'A file that came from two episodes is no version of one of them.');
        self::assertFalse($this->settled([21], EpisodeRenameState::Rename)->wentBefore($left), 'A file still to be renamed did not go before.');
    }

    /** @param list<int> $cameFrom */
    private function settled(array $cameFrom, EpisodeRenameState $state = EpisodeRenameState::Same): EpisodeRenameFile
    {
        return new EpisodeRenameFile(1, '/tv/Show/S01E03.mkv', 1, [3], [3], $state, cameFrom: $cameFrom);
    }
}
