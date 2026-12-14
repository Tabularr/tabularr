<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Paths\TitlePathResolver;
use App\MediaManager\MediaManagerFileRenamers;
use App\MediaManager\MediaManagerTitles;
use App\MetadataProvider\EpisodeMap\EpisodeMapRepository;
use App\MetadataProvider\EpisodeRename\EpisodeRenameRepository;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Rename\ChosenEpisodes;
use App\Tasks\User\Rename\RenameFilesInMediaManager;
use App\Web\Presenters\ChooseAndRenameDialog;
use App\Web\Services\ChooseAndRename;
use App\Web\Services\EpisodeOrderReview;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * Choose Episodes and Rename for a series Sonarr manages. Each file starts on the episode whose title
 * its name gives, two files chosen for one episode are never moved or renamed without the person's
 * answer, because Sonarr's own import keeps one of the two and drops the other with no warning, and
 * part 1 of a pair is the file Sonarr has on the episode already, so no file is put on an episode
 * another file keeps.
 */
final class ChooseAndRenameTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $launched = [];

    public function testEachFileStartsOnTheEpisodeItsNameGives(): void
    {
        $dialog = $this->service()->dialog(18, askSonarr: false)->getValue();

        self::assertSame(['1229', '1228', '1230'], array_map(static fn($file): string => $file->chosen, $dialog->files));
        self::assertSame('Move and Rename 2 Files', $dialog->buttonLabel());
    }

    public function testTwoFilesForOneEpisodeAlwaysAsk(): void
    {
        $started = $this->service()->start(18, [3 => '1229'], '');

        self::assertTrue($started->isFailure());
        self::assertSame([], $this->launched, 'nothing is moved or renamed before the person answers');
        $dialog = $this->service()->dialog(18, [3 => '1229'], askSonarr: false)->getValue();
        self::assertSame(['1229'], array_map(strval(...), array_keys($dialog->sharing())));
    }

    public function testKeepAsPartsMakesTheFileOnTheEpisodePartOne(): void
    {
        $started = $this->service()->start(18, [1 => '1228', 2 => '1228', 3 => '1230'], ChooseAndRenameDialog::PARTS, true);

        self::assertTrue($started->isSuccess(), $started->getMessage());
        $options = $this->launched[0]['options'] ?? [];
        self::assertIsArray($options);
        $text = $options[RenameFilesInMediaManager::OPTION_CHOSEN_EPISODES] ?? '';
        self::assertIsString($text);
        $chosen = ChosenEpisodes::fromText($text);
        self::assertSame([[1, 2]], $chosen->parts, 'part 1 is the file Sonarr has on the episode now');
        self::assertSame([], $chosen->moves, 'part 2 is never sent to an episode another file keeps');
        self::assertSame([1 => [1, 1], 2 => [1, 1]], $chosen->numbers, 'Tabularr puts both parts on the episode');
    }

    private function service(): ChooseAndRename
    {
        $map = self::createStub(EpisodeMapRepository::class);
        $map->method('sonarrPlacement')->willReturn(Result::successWithArray([
            'episodes' => [
                ['id' => 1228, 'season' => 1, 'number' => 1, 'title' => 'Pilot'],
                ['id' => 1229, 'season' => 1, 'number' => 2, 'title' => 'Murmurations'],
                ['id' => 1230, 'season' => 1, 'number' => 3, 'title' => 'The Dead Don\'t Stay Dead'],
            ],
            'files' => [
                ['fileId' => 1, 'path' => '/tv/Show/Season 01/Show - S01E01 - Murmurations.mkv', 'fileName' => 'Show - S01E01 - Murmurations.mkv', 'episodeIds' => [1228]],
                ['fileId' => 2, 'path' => '/tv/Show/Season 01/Show - S01E02 - Pilot.mkv', 'fileName' => 'Show - S01E02 - Pilot.mkv', 'episodeIds' => [1229]],
                ['fileId' => 3, 'path' => '/tv/Show/Season 01/Show - S01E03 - The Dead Dont Stay Dead.mkv', 'fileName' => 'Show - S01E03 - The Dead Dont Stay Dead.mkv', 'episodeIds' => [1230]],
            ],
        ]));
        $handler = self::createStub(TaskHandler::class);
        $handler->method('launch')->willReturnCallback(function (array $launch): Result {
            /** @var array<string, mixed> $launch */
            $this->launched[] = $launch;

            return Result::successWithArray(['job_id' => 1]);
        });

        return new ChooseAndRename(
            $map,
            self::createStub(EpisodeOrderReview::class),
            self::createStub(EpisodeRenameRepository::class),
            self::createStub(TitlePathResolver::class),
            new MediaManagerTitles(self::createStub(\App\MediaManager\MediaManagerPathContexts::class), new \App\MediaManager\MediaManagerTitleRescans([]), new SpyLogger()),
            new MediaManagerFileRenamers([]),
            $handler,
            new TaskRegistry(),
            new ResultHandler(new SpyLogger()),
        );
    }
}
