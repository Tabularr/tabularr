<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeRename;

use App\MetadataProvider\EpisodeRename\EpisodeRenameFile;
use App\MetadataProvider\EpisodeRename\EpisodeRenameState;
use PHPUnit\Framework\TestCase;

/** The numbers of a file, and the ones an order gives it, name every episode. */
final class EpisodeRenameFileTest extends TestCase
{
    public function testEveryEpisodeIsNamed(): void
    {
        $file = new EpisodeRenameFile(1, '/tv/Show/Show - S02E18E20.mkv', 2, [18, 20], [7, 8]);

        self::assertSame('S02E18, E20', $file->number());
        self::assertSame('', $file->newNumber());
        self::assertSame('S03E01-E02, E04', $file->to(3, [1, 2, 4], EpisodeRenameState::Conflict)->newNumber());
        self::assertSame('S03E01', $file->to(3, [1], EpisodeRenameState::Conflict)->newNumber());
    }
}
