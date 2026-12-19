<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionChange;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;
use App\MetadataProvider\EpisodeRename\EpisodeRenameNfoFiles;
use App\Nfo\OtherWriters\NfoOtherWriterText;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Tasks\User\Rename\RenameFromTemplate;
use App\Tasks\User\Rename\RenameToEpisodeOrder;
use App\Web\Services\TaskTargetNotices;
use PHPUnit\Framework\Attributes\CoversClass;
use Tests\Support\EpisodeRenameDatabaseTest;
use Tests\Support\StubConnectionRegistry;

/** What the Run Task panel says of the chosen files above the options of a task. */
#[CoversClass(TaskTargetNotices::class)]
final class TaskTargetNoticesTest extends EpisodeRenameDatabaseTest
{
    /** @var list<ConnectionChange> */
    private array $allowed = [ConnectionChange::WatchHistory];

    private float $secondsALook = 0.0;

    /** @var list<Connection> Media server connections beside plex-1. */
    private array $others = [];

    public function testPlexLosesWhatWasSetByHand(): void
    {
        $this->series(1, plex: true);

        self::assertSame(['Episodes that get another season or number lose the posters and locks set on them by hand in Plex.'], $this->notices([], [$this->root]));
    }

    public function testSonarrsSeriesAreCounted(): void
    {
        $this->series(1, sonarr: true);
        self::assertSame(['Sonarr manages this series and would rename the files back to TVDB\'s episode numbers, so this task skips the series.'], $this->notices([], [$this->show . ' One']));

        $this->series(2);
        $this->series(3);
        self::assertSame(['Sonarr manages 1 of the 3 series and would rename that series\' files back to TVDB\'s episode numbers, so this task skips it.'], $this->notices([], [$this->root]));
        $this->manage(2);
        self::assertSame(['Sonarr manages 2 of the 3 series and would rename those series\' files back to TVDB\'s episode numbers, so this task skips them.'], $this->notices([], [$this->root]));
        $this->manage(3);
        self::assertSame(['Sonarr manages all 3 series and would rename their files back to TVDB\'s episode numbers, so this task skips them.'], $this->notices([], [$this->root]));
    }

    public function testAServerThatIsNotPermittedIsNamed(): void
    {
        $this->series(1, plex: true);
        $this->allowed = [];

        self::assertSame(NameMark::fromStars('Watch history of Plex is saved and not put back, because Allow Writing Watch History is off under its *Permissions* in ') . NameMark::of(SettingsPath::Connections->value) . '.', $this->notices([], [$this->root])[1]);
    }

    /** With two Plex servers, the notice names the one that holds the series, not every Plex connection whose permission is off. */
    public function testOnlyAServerThatHoldsTheSeriesIsNamed(): void
    {
        $this->exec("INSERT INTO connections (id, config_key, name, type) VALUES (5, 'plex-2', 'Attic', 'plex')");
        $this->others = [new Connection('plex-2', 'Attic', 'plex', true, '127.0.0.2', 32400, false, '', 'token', '')];
        $this->series(1, plex: true);

        self::assertCount(1, $this->notices([], [$this->root]), 'Attic holds no chosen series, so its watch history is neither saved nor put back.');

        $this->exec("UPDATE mediaserver_titles SET connection_id = 5 WHERE media_title_id = 1");
        self::assertSame(NameMark::fromStars('Watch history of Attic is saved and not put back, because Allow Writing Watch History is off under its *Permissions* in ') . NameMark::of(SettingsPath::Connections->value) . '.', $this->notices([], [$this->root])[1]);

        $this->series(2, plex: true);
        $this->allowed = [];
        self::assertSame(NameMark::fromStars('Watch history of Plex and Attic is saved and not put back, because Allow Writing Watch History is off under their *Permissions* in ') . NameMark::of(SettingsPath::Connections->value) . '.', $this->notices([], [$this->root])[1]);
    }

    public function testASelectionOfFilesIsReadByItsFiles(): void
    {
        $this->series(1, plex: true);
        $this->series(2, sonarr: true);

        self::assertCount(1, $this->notices([1001], []));
        self::assertCount(2, $this->notices([1001, 1002], []));
        self::assertSame([], $this->notices([], [$this->root . '/Show']), 'Show 2 is another folder.');
    }

    /** The NFO of a series Sonarr holds moves nowhere, because that series is skipped. */
    public function testItCountsTheNfoFilesBesideTheEpisodes(): void
    {
        $this->episode('Season 01/Show - S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 01/Show - S01E02.mkv', 1, [2], ['b']);
        file_put_contents($this->show . '/tvshow.nfo', 'of the series');
        self::assertSame([], $this->notices([], [$this->root]));

        file_put_contents($this->show . '/Season 01/Show - S01E01.nfo', 'of the episode');
        self::assertSame(['1 episode has an NFO file beside it. The NFO file moves along and keeps the old number, and a media server that reads NFO files goes by it.'], $this->notices([], [$this->root]));

        file_put_contents($this->show . '/Season 01/Show - S01E02.nfo', 'of the episode');
        self::assertSame(['2 episodes have an NFO file beside them. The NFO files move along and keep the old numbers, and a media server that reads NFO files goes by them.'], $this->notices([], [$this->root]));

        $this->manage(1);
        self::assertCount(1, $this->notices([], [$this->root]));
        self::assertStringNotContainsString('NFO', $this->notices([], [$this->root])[0]);
    }

    /** Listing the folders of hundreds of series on a share takes as long as it takes. */
    public function testTheCountEndsWithItsTime(): void
    {
        $this->episode('Season 01/Show - S01E01.mkv', 1, [1], ['a']);
        $this->episode('Season 02/Show - S02E01.mkv', 2, [1], ['b']);
        file_put_contents($this->show . '/Season 01/Show - S01E01.nfo', 'x');
        file_put_contents($this->show . '/Season 02/Show - S02E01.nfo', 'x');
        $this->secondsALook = 60;

        self::assertStringStartsWith('At least 1 episode has an NFO file', $this->notices([], [$this->root])[0]);
    }

    public function testAnotherTaskHasNothingToSay(): void
    {
        $this->series(1, plex: true);

        self::assertSame([], $this->service()->of(RenameFromTemplate::class, [], [$this->root])->getValue());
    }

    public function testWhoElseWritesNfoFilesIsOneLine(): void
    {
        self::assertSame(['Sonarr writes them too.'], $this->service()->of(WriteNfoFiles::class, [7], ['/tv'])->getValue());
        self::assertSame([], $this->service()->of(WriteNfoFiles::class, [8], [])->getValue());
    }

    private function series(int $id, bool $plex = false, bool $sonarr = false): void
    {
        $folder = $id === 1 ? $this->show . ' One' : $this->root . '/Show ' . $id;
        if ($id > 1) {
            $this->exec("INSERT INTO media_titles (id, title, title_path, kind, created_at, updated_at) VALUES ({$id}, 'Show', '{$folder}', 'series', '" . self::NOW . "', '" . self::NOW . "')");
        }
        $path = ($id === 1 ? $this->show . ' One' : $folder) . '/S01E01.mkv';
        $file = 1000 + $id;
        $this->exec("INSERT INTO media_items (id, media_title_id, kind, created_at, updated_at) VALUES ({$file}, {$id}, 'media', '" . self::NOW . "', '" . self::NOW . "')");
        $this->exec("INSERT INTO media_files (id, media_item_id, file_path, filename, file_extension, file_size, file_mtime, created_at) VALUES ({$file}, {$file}, '{$path}', 'S01E01.mkv', 'mkv', 1, 1, '" . self::NOW . "')");
        if ($plex) {
            $this->exec("INSERT INTO mediaserver_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$id}, 2, 'plex', '90{$id}', '" . self::NOW . "', '" . self::NOW . "')");
        }
        if ($sonarr) {
            $this->manage($id);
        }
    }

    private function manage(int $id): void
    {
        $this->exec("INSERT INTO mediamanager_titles (media_title_id, connection_id, service, remote_id, created_at, updated_at) VALUES ({$id}, 4, 'sonarr', '{$id}', '" . self::NOW . "', '" . self::NOW . "')");
    }

    /**
     * @param list<int> $files
     * @param list<string> $folders
     * @return list<string>
     */
    private function notices(array $files, array $folders): array
    {
        $notices = $this->service()->of(RenameToEpisodeOrder::class, $files, $folders);
        self::assertTrue($notices->isSuccess(), $notices->getMessage());

        return $notices->getValue();
    }

    private function service(): TaskTargetNotices
    {
        $clock = self::createStub(MonotonicClock::class);
        $now = 0.0;
        $clock->method('now')->willReturnCallback(function () use (&$now): float {
            $now += $this->secondsALook;

            return $now;
        });

        return new TaskTargetNotices($this->renameRepository(), new EpisodeRenameNfoFiles($this->renameRepository(), $clock), StubConnectionRegistry::of([
            new Connection('plex-1', 'Plex', 'plex', true, '127.0.0.1', 32400, false, '', 'token', '', [], allowedChanges: $this->allowed),
            ...$this->others,
        ]), $this->otherWriters());
    }

    private function otherWriters(): NfoOtherWriterText
    {
        $text = self::createStub(NfoOtherWriterText::class);
        $text->method('ofChosen')->willReturnCallback(fn(array $files, array $folders): string => [$files, $folders] === [[7], ['/tv']] ? 'Sonarr writes them too.' : '');

        return $text;
    }
}
