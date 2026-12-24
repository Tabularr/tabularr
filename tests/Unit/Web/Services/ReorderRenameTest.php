<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\MetadataProvider\EpisodeRename\OwedReorder;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Services\EpisodeOrderReview;
use App\Web\Services\ReorderRename;
use Tests\Support\EpisodeRenameDatabaseTest;
use Tests\Support\Logging\SpyLogger;

/** What a rename a person asked for is held against when it is carried out later than it was asked for. */
final class ReorderRenameTest extends EpisodeRenameDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->episode('Season 01/Show - S01E03 - Three.mkv', 1, [3], ['e3']);
        $this->episode('Season 01/Show - S01E04 - Four.mkv', 1, [4], ['e4']);
    }

    public function testTheRequestIsForTheFolderTheSeriesIsInNow(): void
    {
        $asked = $this->asked();
        self::assertEquals($asked, $this->rename()->inItsFolderNow($asked)->getValue());

        $this->exec("UPDATE media_titles SET title_path = '/anime/Show (2020)' WHERE id = 1");
        self::assertEquals($asked->inFolder('/anime/Show (2020)'), $this->rename()->inItsFolderNow($asked)->getValue());
    }

    /** A folder renamed to a name without its year or ID is another title to a library scan, which merges the series into it. */
    public function testTheRequestFollowsASeriesThatWasMergedIntoAnotherTitle(): void
    {
        $asked = $this->asked();
        $now = self::NOW;
        $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES (2, 'Show [new]', '/tv/Show [new]', 'series', '{$now}', '{$now}')");
        $this->exec('UPDATE media_titles SET merged_into_id = 2 WHERE id = 1');
        $this->exec("INSERT INTO media_volumes (id, media_title_id, number, created_at, updated_at) VALUES (90, 2, 1, '{$now}', '{$now}'), (91, 2, 2, '{$now}', '{$now}')");
        $this->exec("INSERT INTO media_entries (id, media_volume_id, media_title_id, number, created_at, updated_at) VALUES (903, 90, 2, 3, '{$now}', '{$now}'), (904, 90, 2, 4, '{$now}', '{$now}'), (913, 91, 2, 3, '{$now}', '{$now}')");
        $this->exec('UPDATE media_items SET media_title_id = 2');

        $found = $this->rename()->inItsFolderNow($asked)->getValue();

        self::assertInstanceOf(OwedReorder::class, $found);
        self::assertSame([2, '/tv/Show [new]', [903 => ['e4'], 904 => ['e3']], 4], [$found->titleId, $found->titlePath, $found->answers, $found->id]);

        // An episode the other title does not have keeps its entry, which no choice can be kept for, so the person is told.
        $this->exec('DELETE FROM media_entries WHERE id = 904');
        self::assertSame([903 => ['e4'], $this->entryId(1, 4) => ['e3']], $this->rename()->inItsFolderNow($asked)->getValue()?->answers);
    }

    /** The rows of a series outlive its files, so a series without a live file is one the library no longer has. */
    public function testASeriesWithoutAFileIsGone(): void
    {
        $this->exec("UPDATE media_files SET deleted_at = '" . self::NOW . "'");

        $gone = $this->rename()->inItsFolderNow($this->asked());

        self::assertTrue($gone->isSuccess());
        self::assertNull($gone->getValue());
    }

    public function testADatabaseThatIsBusyIsNoAnswer(): void
    {
        $busy = self::createStub(EpisodeRenameRepository::class);
        $busy->method('whereNow')->willReturn(Result::databaseFailure('database is locked'));

        self::assertTrue($this->rename($busy)->inItsFolderNow($this->asked())->isDatabaseFailure());
    }

    private function asked(): OwedReorder
    {
        return new OwedReorder(4, 1, $this->show, 'themoviedb', [$this->entryId(1, 3) => ['e4'], $this->entryId(1, 4) => ['e3']], '', new ProcessIdentity(7, 'mark'), 1);
    }

    private function rename(?EpisodeRenameRepository $titles = null): ReorderRename
    {
        return new ReorderRename(self::createStub(EpisodeOrderReview::class), $titles ?? $this->renameRepository(), self::createStub(TaskHandler::class), new TaskRegistry(), new ResultHandler(new SpyLogger()));
    }
}
