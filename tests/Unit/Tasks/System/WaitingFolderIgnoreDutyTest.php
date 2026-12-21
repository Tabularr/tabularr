<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\System;

use App\Core\Files\TempDirectoryNames;
use App\Core\Models\Result;
use App\Core\Process\ProcessIdentity;
use App\Core\Utils\ResultHandler;
use App\Library\Rename\NameTradeAside;
use App\Library\Rename\NameTradeMember;
use App\Tasks\Staging\StagedFile;
use App\Tasks\Staging\StagedFileRole;
use App\Tasks\Staging\StagedOutput;
use App\Tasks\Staging\StagedOutputRepository;
use App\Tasks\System\WaitingFolderIgnoreDuty;
use PHPUnit\Framework\TestCase;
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

        $duty = new WaitingFolderIgnoreDuty($staged, $owed->repository, FileTransferFactory::sameDevice(), new ResultHandler(new SpyLogger()));
        self::assertTrue($duty->tick()->isSuccess());

        self::assertSame('', file_get_contents($tmp . '/.ignore'));
        self::assertSame('', file_get_contents($trading . '/.ignore'));
        self::assertFileDoesNotExist($season . '/.ignore');
        self::assertGreaterThan(0, $duty->secondsUntilNextTick(), 'The folders are marked once a runner, not on every pass.');
    }
}
