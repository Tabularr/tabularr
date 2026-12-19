<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider\EpisodeRename;

use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\EpisodeRenameDatabaseTest;

/**
 * A run that renames title folders keeps the watch history of its series alone, because a save
 * reads a title's episodes, so it asks which of its folders hold a series.
 */
#[CoversClass(EpisodeRenameRepository::class)]
final class SeriesFoldersAmongTest extends EpisodeRenameDatabaseTest
{
    public function testOnlyTheFoldersOfSeriesAreAnswered(): void
    {
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, release_year, created_at, updated_at) VALUES
            (2, 'Film', '{$this->root}/Film', 'movie', 2001, '" . self::NOW . "', '" . self::NOW . "'),
            (3, 'Album', '{$this->root}/Album', 'album', 2002, '" . self::NOW . "', '" . self::NOW . "')");

        $series = $this->renameRepository()->seriesFoldersAmong([$this->root . '/Film', $this->show, $this->root . '/Album', $this->root . '/Unknown']);

        self::assertTrue($series->isSuccess(), $series->getMessage());
        self::assertSame([$this->show], $series->getValue());
    }
}
