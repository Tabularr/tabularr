<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Services;

use App\Connections\Servarr\Clients\SonarrManualImportClient;
use App\Connections\Servarr\Models\ServarrCommandStatus;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Connections\Servarr\Updates\ServarrProcessor;
use App\Core\Models\Result;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaManager\MediaManagerPorts;

/**
 * Moving files of a Sonarr series to other episodes, as Sonarr's Manage Episodes does. Measured on a
 * lab Sonarr 4: one Manual Import command with the import mode `auto` keeps every file of a swap and
 * of a rotation where it is with its name, and two files sent to one episode keep the last and drop
 * the other from Sonarr with no warning. So every move goes in one command, and two files for one
 * episode move nothing.
 */
final class ServarrTitleCommandsMoveTest extends TestCase
{
    private const string FOLDER = '/media/Show (2012)';

    public function testASwapGoesToSonarrAsOneCommandThatKeepsBothFiles(): void
    {
        $sent = $this->moved([
            self::FOLDER . '/Season 01/Show - S01E01 - Murmurations.mkv' => [1229],
            self::FOLDER . '/Season 01/Show - S01E02 - Pilot.mkv'        => [1228],
        ]);

        self::assertCount(1, $sent, 'one command for every file');
        self::assertSame([[1229], [1228]], array_column($sent[0], 'episodeIds'));
        self::assertSame([2030, 2031], array_column($sent[0], 'episodeFileId'), 'each file is the one Sonarr manages, so Sonarr keeps it');
    }

    public function testARotationOfThreeGoesToSonarrAsOneCommand(): void
    {
        $sent = $this->moved([
            self::FOLDER . '/Season 01/Show - S01E03 - Crowd.mkv' => [1232],
            self::FOLDER . '/Season 01/Show - S01E04 - Dead.mkv'  => [1230],
            self::FOLDER . '/Season 01/Show - S01E05 - Hero.mkv'  => [1231],
        ]);

        self::assertCount(1, $sent);
        self::assertSame([[1232], [1230], [1231]], array_column($sent[0], 'episodeIds'));
    }

    public function testTwoFilesForOneEpisodeMoveNothing(): void
    {
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::never())->method('manualImportAndWait');

        $moved = $this->commands($commands)->moveToEpisodes($this->title(), [
            self::FOLDER . '/Season 01/Show - S01E01 - Murmurations.mkv' => [1228],
            self::FOLDER . '/Season 01/Show - S01E02 - Pilot.mkv'        => [1228],
        ]);

        self::assertTrue($moved->isFailure());
    }

    public function testAFileSonarrDoesNotListMovesNothing(): void
    {
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::never())->method('manualImportAndWait');

        $moved = $this->commands($commands)->moveToEpisodes($this->title(), [
            self::FOLDER . '/Season 01/Show - S01E01 - Murmurations.mkv' => [1229],
            self::FOLDER . '/Season 01/Show - S01E09 - Elsewhere.mkv'    => [1228],
        ]);

        self::assertTrue($moved->isFailure());
    }

    /**
     * A file Sonarr keeps on an episode that another file moves to would be replaced by it, which
     * Sonarr does on import, so nothing moves unless that file moves away in the same step.
     */
    public function testAFileOnAnEpisodeAnotherMovesToIsNeverReplaced(): void
    {
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::never())->method('manualImportAndWait');

        $moved = $this->commands($commands)->moveToEpisodes($this->title(), [
            self::FOLDER . '/Season 01/Show - S01E01 - Murmurations.mkv' => [1229],
        ]);

        self::assertTrue($moved->isFailure());
        self::assertStringContainsString('S01E02 - Pilot', $moved->getMessage());
    }

    /**
     * @param array<string, list<int>> $moves
     * @return list<list<array<string, mixed>>> The files of each command sent.
     */
    private function moved(array $moves): array
    {
        $sent = [];
        $commands = $this->createMock(ServarrCommandProcessor::class);
        $commands->expects(self::once())->method('manualImportAndWait')->willReturnCallback(static function (ServarrContext $context, int $itemId, array $files) use (&$sent): Result {
            /** @var list<array<string, mixed>> $files */
            $sent[] = $files;

            return Result::successWithObject(ServarrCommandStatus::Completed);
        });

        self::assertTrue($this->commands($commands)->moveToEpisodes($this->title(), $moves)->isSuccess());

        return $sent;
    }

    private function commands(ServarrCommandProcessor $commands): \App\Connections\Servarr\Services\ServarrTitleCommands
    {
        $listed = [];
        foreach (['S01E01 - Murmurations' => 2030, 'S01E02 - Pilot' => 2031, 'S01E03 - Crowd' => 2032, 'S01E04 - Dead' => 2033, 'S01E05 - Hero' => 2034] as $name => $fileId) {
            $listed[] = [
                'path' => '/tv' . substr(self::FOLDER, 6) . '/Season 01/Show - ' . $name . '.mkv',
                'relativePath' => 'Season 01/Show - ' . $name . '.mkv',
                'episodeFileId' => $fileId,
                'episodes' => [['id' => 1228 + ($fileId - 2030)]],
                'quality' => ['quality' => ['id' => 3]],
                'languages' => [['id' => 1]],
            ];
        }
        $manualImport = self::createStub(SonarrManualImportClient::class);
        $manualImport->method('files')->willReturn(Result::successWithArray($listed));

        return MediaManagerPorts::servarrCommands(self::createStub(ServarrProcessor::class), $commands, self::createStub(ServarrFileRenameProcessor::class), $manualImport);
    }

    private function title(): ServarrTitleRef
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);

        return new ServarrTitleRef(new ServarrContext($meta, self::FOLDER, 'http://host', 'key', 1, 'Sonarr'), 18);
    }
}
