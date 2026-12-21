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

    /**
     * A dialog's form and a launch name the live file in the field they sent, whatever else they
     * sent stays, and a request that names only live files stays the same request.
     */
    public function testAPostedSelectionAndANamedFileGoOnWithTheLiveFiles(): void
    {
        $old = $this->file('a.mkv', DeleteReason::CHANGED);
        $live = $this->file('a.mkv');
        $other = $this->file('c.mkv');
        $current = $this->current();

        $posted = $current->posted(new Request('POST', '/ui/tasks/launch', body: ['media_file_ids' => [$old, $other], 'task_key' => 'k']), 'media_file_ids');
        self::assertSame(['media_file_ids' => [$live, $other], 'task_key' => 'k'], $posted->getBodyParams());
        $whole = new Request('POST', '/ui/tasks/launch', body: ['media_file_ids' => [$live]]);
        self::assertSame($whole, $current->posted($whole, 'media_file_ids'));

        $inBody = $current->named(new Request('POST', '/partials/ctx-dialog/rename', ['file_id' => (string) $other], body: ['file_id' => (string) $old, 'new_name' => 'b.mkv']));
        self::assertSame(['file_id' => $live, 'new_name' => 'b.mkv'], $inBody->getBodyParams());
        self::assertSame((string) $other, $inBody->getQueryParam('file_id'), 'the body names the file, so the query stays');
        $inQuery = $current->named(new Request('GET', '/partials/ctx-dialog/rename', ['file_id' => (string) $old]));
        self::assertSame($live, $inQuery->getQueryParam('file_id'));
        $named = new Request('GET', '/partials/ctx-dialog/rename', ['file_id' => (string) $live]);
        self::assertSame($named, $current->named($named));
        $none = new Request('GET', '/partials/ctx-dialog/rename', ['folder_path' => '/a']);
        self::assertSame($none, $current->named($none));

        $trash = $current->selected(new Request('GET', '/partials/ctx-dialog/trash', ['files' => [(string) $old]]), 'files');
        self::assertSame([$live], $trash->getQueryParam('files'));
    }

    /** The plan of an open Edit Tracks dialog runs on the live file, and the page hears about it under the ID it knows. */
    public function testAnEditTracksPlanGoesOnWithTheLiveFile(): void
    {
        $old = $this->file('a.mkv', DeleteReason::CHANGED);
        $live = $this->file('a.mkv');
        $other = $this->file('c.mp4');
        $tracks = [['source_stream_order' => 0]];
        $entry = static fn(int $id, string $path, string $container): array => ['media_file_id' => $id, 'path' => $path, 'container' => $container, 'tracks' => $tracks];

        $followed = $this->current()->planned(['version' => 2, 'entries' => [$entry($old, '/where/it/was.avi', 'avi'), $entry($other, '/c.mp4', 'mp4')]]);

        self::assertEquals(['version' => 2, 'entries' => [$entry($live, $this->root . '/a.mkv', 'mkv'), $entry($other, '/c.mp4', 'mp4')]], $followed['plan']);
        self::assertSame([$live => $old], $followed['opened']);
        self::assertSame([['media_file_id' => $old, 'code' => 'x'], ['media_file_id' => $other], ['media_file_id' => null]], CurrentFile::asOpened([['media_file_id' => $live, 'code' => 'x'], ['media_file_id' => $other], ['media_file_id' => null]], $followed['opened']));
        self::assertSame([$old => 'a', $other => 'c'], CurrentFile::byOpened([$live => 'a', $other => 'c'], $followed['opened']));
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
