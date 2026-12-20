<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\Files;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\ResultHandler;
use App\Library\Files\DeleteReason;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Web\Http\Request;
use App\Web\Services\Files\CurrentFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Subtitles\SeedsSubtitleLibrary;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** A route that shows a file as it is now gets the file that took the place of the one the page names. */
#[CoversClass(CurrentFile::class)]
final class CurrentFileTest extends TestCase
{
    use CreatesTemporaryDirectories;
    use SeedsSubtitleLibrary;

    private string $root;

    protected function setUp(): void
    {
        $this->root = $this->createTemporaryDirectory('current-file');
        $this->seedShow($this->libraryDatabase($this->root . '/db')->getDb(), 'A', $this->root);
    }

    protected function tearDown(): void
    {
        $this->closeLibraryDatabases();
    }

    public function testAReplacedFileBecomesTheOneInItsPlace(): void
    {
        $old = $this->file('a.mkv', DeleteReason::CHANGED);
        $live = $this->file('a.mkv');
        $trashed = $this->file('b.mkv', DeleteReason::TRASHED);
        $current = $this->current();

        self::assertSame([$live, $live, $trashed, 999, 0], array_map($current->idOf(...), [$old, $live, $trashed, 999, 0]));
        $request = (new Request('GET', '/ui/files/' . $old . '/mediainfo'))->withRouteParams(['mediaFileId' => (string) $old, 'audioTrack' => '2']);
        self::assertSame(['mediaFileId' => (string) $live, 'audioTrack' => '2'], $current->routed($request)->getRouteParams());
        $same = (new Request('GET', '/media/' . $live . '/detail'))->withRouteParams(['id' => (string) $live]);
        self::assertSame($same, $current->routed($same, 'id'));
    }

    /** A dialog opened on a selection keeps its order and lists a file once, though two of its versions were selected. */
    public function testASelectionGoesOnWithTheLiveFiles(): void
    {
        $old = $this->file('a.mkv', DeleteReason::CHANGED);
        $live = $this->file('a.mkv');
        $other = $this->file('c.mkv');
        $current = $this->current();

        $selected = $current->selected(new Request('GET', '/partials/ctx-dialog/edit-tracks', ['file_ids' => [(string) $other, (string) $old, (string) $live, '999']]));
        $whole = new Request('GET', '/partials/ctx-dialog/edit-tracks', ['file_ids' => [(string) $other, (string) $live]]);

        self::assertSame([$other, $live, 999], $selected->getQueryParam('file_ids'));
        self::assertSame($whole, $current->selected($whole));
        $none = new Request('GET', '/partials/ctx-dialog/edit-tracks');
        self::assertSame($none, $current->selected($none));
    }

    private function current(): CurrentFile
    {
        $db = $this->openLibraryDatabase();
        $logger = new SpyLogger();
        $runners = new SqliteRunnerFactory();
        $files = new MediaFileRepository($db, $logger, $runners);
        $events = new MediaFileEventRepository($db, $runners, $logger);

        return new CurrentFile(new LiveFileFinder($files, $events, $logger), $files, new ResultHandler($logger));
    }

    private function file(string $name, ?string $reason = null): int
    {
        $db = $this->openLibraryDatabase()->getDb();
        if ($reason === null) {
            return $this->seedFile($db, $this->root . '/' . $name, null);
        }
        $id = $this->seedFile($db, $this->root . '/' . $name, null, deletedAt: '2026-12-01 10:00:00');
        $db->exec('UPDATE media_files SET deleted_reason = \'' . $reason . '\' WHERE id = ' . $id);

        return $id;
    }
}
