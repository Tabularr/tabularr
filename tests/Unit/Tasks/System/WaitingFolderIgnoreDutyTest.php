<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Files\TempDirectoryNames;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\Library\Rename\NameTradeAside;
use App\Library\Rename\NameTradeMember;
use App\MediaServer\Notify\MediaServerNotifier;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\System\WaitingFolderIgnoreDuty;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\Library\OwedNameTradesFactory;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * A folder a file waited in before Tabularr wrote an `.ignore` file into such folders, one an
 * older version made, gets the file once the background runner starts after the update, so the
 * file that waits there is kept out of Emby on Windows too.
 */
final class WaitingFolderIgnoreDutyTest extends TestCase
{
    use CreatesTemporaryDirectories;

    public function testTheFoldersFilesWaitInGetAnIgnoreFileOnceTheRunnerStarts(): void
    {
        $root = $this->createTemporaryDirectory('waiting-ignore');
        $season = $root . '/Show/Season 01';
        $tmp = $season . '/.tmp';
        $trading = TempDirectoryNames::tradingNamesFolder($season, '0123abcd');
        foreach ([$tmp, $trading] as $folder) {
            mkdir($folder, 0777, true);
        }
        file_put_contents($tmp . '/.E01.aaaa1111.mkv', 'waits in Staged Files');
        file_put_contents($trading . '/E02.mkv', 'waits for its new name');
        file_put_contents($season . '/E01.mkv', 'the original');

        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('listWaiting')->willReturn(Result::successWithArray([new StagedOutput(
            1,
            1,
            'task',
            1,
            $season . '/E01.mkv',
            1,
            1,
            [new StagedFile($tmp . '/.E01.aaaa1111.mkv', $season . '/E01.mkv', StagedFileRole::Replacement)],
            1,
            '2026-12-20 00:00:00',
        )]));
        $owed = new OwedNameTradesFactory();
        $id = $owed->repository->write([new NameTradeMember($season . '/E02.mkv', $season . '/E03.mkv')], new ProcessIdentity(42, 'mark'), 1)->getValue();
        self::assertIsInt($id);
        $owed->repository->update($id, [new NameTradeAside(0, $season . '/E02.mkv', $trading . '/E02.mkv', $season . '/E02.mkv')], [])->getValue();

        $duty = $this->duty($staged, $owed->repository, self::createStub(MediaServerNotifier::class), $root);
        self::assertTrue($duty->tick()->isSuccess());

        self::assertSame('', file_get_contents($tmp . '/.ignore'));
        self::assertSame('', file_get_contents($trading . '/.ignore'));
        self::assertFileDoesNotExist($season . '/.ignore');
        self::assertGreaterThan(0, $duty->secondsUntilNextTick(), 'The folders are marked once a runner, not on every pass.');
    }

    /**
     * A title whose waiting folders get their first `.ignore` file is sent one library scan of its
     * folder, never a metadata refresh, however many of its folders got one, so Emby on Windows drops
     * a copy it listed before the update. The scan waits ten minutes after the file is written,
     * because Windows reading a Samba share keeps the listing of a folder it holds a directory lease
     * on, and a scan in the first minutes read the folder without its new file (lab guest 1625,
     * 2026-12-21). A later start, where every folder has its file, sends none.
     */
    public function testATitleWhoseFolderGotItsFirstIgnoreFileIsSentOneLibraryScanAndALaterStartNone(): void
    {
        $root = $this->createTemporaryDirectory('waiting-ignore-scan');
        $outputs = [];
        foreach (['Show/Season 01', 'Show/Season 02', 'Other Show/Season 01'] as $index => $folder) {
            mkdir($root . '/' . $folder . '/.tmp', 0777, true);
            file_put_contents($root . '/' . $folder . '/.tmp/.E01.aaaa111' . $index . '.mkv', 'waits');
            $outputs[] = new StagedOutput($index + 1, 1, 'task', $index + 1, $root . '/' . $folder . '/E01.mkv', 1, 1, [
                new StagedFile($root . '/' . $folder . '/.tmp/.E01.aaaa111' . $index . '.mkv', $root . '/' . $folder . '/E01.mkv', StagedFileRole::Replacement),
            ], 1, '2026-12-20 00:00:00');
        }
        file_put_contents($root . '/Other Show/Season 01/.tmp/.ignore', '');
        $staged = self::createStub(StagedOutputRepository::class);
        $staged->method('listWaiting')->willReturn(Result::successWithArray($outputs));
        $owed = new OwedNameTradesFactory();

        $notifier = $this->createMock(MediaServerNotifier::class);
        $notifier->expects(self::once())->method('afterWaitingFoldersMarked')->with([$root . '/Show'])->willReturn(['Emby']);
        $clock = new SettableMonotonicClock();
        $duty = $this->duty($staged, $owed->repository, $notifier, $root, $clock);
        self::assertTrue($duty->tick()->isSuccess());
        self::assertFileExists($root . '/Show/Season 01/.tmp/.ignore', 'The .ignore file is written at once.');
        self::assertSame(600, $duty->secondsUntilNextTick(), 'The library scan waits ten minutes after the .ignore file.');
        $clock->advance(599);
        self::assertSame(1, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isNoOp(), 'A pass before the ten minutes sends nothing.');
        $clock->advance(1);
        self::assertSame(0, $duty->secondsUntilNextTick());
        self::assertTrue($duty->tick()->isSuccess());
        self::assertGreaterThan(3600, $duty->secondsUntilNextTick(), 'Once sent, the duty rests.');
        // A pass after the scan sends nothing more, which the notifier's single expected call holds.
        $duty->tick()->log(new ResultHandler(new SpyLogger()), __METHOD__);

        $later = $this->createMock(MediaServerNotifier::class);
        $later->expects(self::never())->method('afterWaitingFoldersMarked');
        self::assertTrue($this->duty($staged, $owed->repository, $later, $root)->tick()->isSuccess());
    }

    private function duty(StagedOutputRepository $staged, \App\Library\Rename\OwedNameTradeRepository $trades, MediaServerNotifier $notifier, string $root, ?SettableMonotonicClock $clock = null): WaitingFolderIgnoreDuty
    {
        $titles = self::createStub(TitlePathResolver::class);
        $titles->method('getTitlePath')->willReturnCallback(static function (string $path) use ($root): string {
            $below = substr(str_replace('\\', '/', $path), strlen(str_replace('\\', '/', $root)) + 1);

            return $root . '/' . explode('/', $below)[0];
        });

        return new WaitingFolderIgnoreDuty($staged, $trades, FileTransferFactory::sameDevice(), new ResultHandler(new SpyLogger()), $titles, $notifier, $clock ?? new SettableMonotonicClock());
    }
}
