<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Nfo\Writing\NfoMark;
use App\Nfo\Writing\NfoPlan;
use App\Nfo\Writing\NfoTagChange;
use App\Nfo\Writing\NfoXml;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Jobs\TaskJob;
use App\Tasks\Jobs\TaskJobRepository;
use App\Tasks\User\Metadata\LockMetadataInPlex;
use App\Tasks\User\Metadata\WriteNfoFiles;
use App\Web\Presenters\Diff\DiffTone;
use App\Web\Presenters\NfoCompare\NfoCompareDiff;
use App\Web\Presenters\NfoCompare\NfoCompareRow;
use App\Web\Services\Files\NfoCompareReader;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FixedInstallationId;
use Tests\Support\NfoWriterDatabaseTest;
use Tests\Support\Web\CheckedViewRenderer;

/** What a dry run of Write NFO Files would make of one file, beside the file as it is. */
final class NfoCompareTest extends NfoWriterDatabaseTest
{
    private const string VIEWS = __DIR__ . '/../../../src/Web/Views';

    public function testEachTagSaysWhatBecomesOfItAndWhereItsValueComesFrom(): void
    {
        $this->insert('mediaserver_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 2, 'service' => 'plex', 'remote_id' => '70', 'guid' => 'plex://show/1', 'tagline' => 'Their line.']);
        $this->sonarr();
        $this->write($this->planSeries());
        $this->exec('DELETE FROM mediaserver_titles');
        $this->exec('UPDATE mediamanager_titles SET certification = NULL, summary_id = ' . $this->summary('A crew takes one job.'));
        $this->credit('actor', 'Nathan Fillion', 'Mal');
        $before = file_get_contents($this->seriesFile());

        $compared = $this->compared($this->seriesFile());

        $rows = self::rowsOf($compared['diff']);
        self::assertSame([NfoTagChange::Changed, DiffTone::Warning, 'From Sonarr', ''], [$rows['Plot']->change, $rows['Plot']->tone(), $rows['Plot']->afterNote, $rows['Plot']->beforeNote]);
        self::assertContains('any', self::marked($rows['Plot']->before));
        self::assertContains('one', self::marked($rows['Plot']->after));
        self::assertSame([NfoTagChange::Removed, null, 'No source gives it anymore', ''], [$rows['Content Rating']->change, $rows['Content Rating']->after, $rows['Content Rating']->beforeNote, $rows['Content Rating']->afterNote]);
        self::assertSame([NfoTagChange::Kept, DiffTone::Info, 'Kept, from Plex'], [$rows['Tagline']->change, $rows['Tagline']->tone(), $rows['Tagline']->afterNote]);
        self::assertSame([NfoTagChange::Added, null], [$rows['Actors']->change, $rows['Actors']->before]);
        self::assertSame('Nathan Fillion as Mal', self::text($rows['Actors']->after));
        self::assertSame([NfoTagChange::Same, DiffTone::None, 'From Sonarr'], [$rows['Title']->change, $rows['Title']->tone(), $rows['Title']->afterNote]);
        self::assertSame("Drama\nScience Fiction", self::text($rows['Genres']->after));
        self::assertSame([1, 1, 1, 1], array_map($compared['diff']->count(...), ['changed', 'added', 'removed', 'kept']));
        self::assertSame(count($rows) - 4, $compared['diff']->sameCount);
        self::assertSame(['tvshow.nfo', false], [$compared['name'], $compared['theirs']]);
        self::assertGreaterThan(0, $compared['mtime']);
        self::assertStringEqualsFile($this->seriesFile(), (string) $before, 'Nothing is written.');
    }

    /** A run with Fill Missing Tags shows what it adds, and every tag of theirs as it is. */
    public function testAFillShowsWhatItWouldAdd(): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), "<tvshow>\n  <title>Their name</title>\n  <custom>x</custom>\n</tvshow>\n");

        $compared = $this->compared($this->seriesFile(), [WriteNfoFiles::OPTION_OTHERS => WriteNfoFiles::OTHERS_FILL]);

        $rows = self::rowsOf($compared['diff']);
        self::assertSame([true, true], [$compared['theirs'], $compared['fills']]);
        self::assertSame([NfoTagChange::Same, 'Their name'], [$rows['Title']->change, self::text($rows['Title']->after)], 'Their title stays.');
        self::assertSame([NfoTagChange::Added, 'From Sonarr'], [$rows['Plot']->change, $rows['Plot']->afterNote]);
        self::assertArrayNotHasKey('TheTVDB ID', $rows, 'A fill writes no id.');
        self::assertSame(0, $compared['diff']->count('removed') + $compared['diff']->count('changed'));
        self::assertStringContainsString('What Fill Missing Tags would write', $this->html($compared));
    }

    public function testAFileThatIsNotThereYetIsAllAdded(): void
    {
        $this->sonarr();

        $compared = $this->compared($this->firstVideo());

        self::assertSame(['Firefly (2002) - S01E01 - Serenity.nfo', 0], [$compared['name'], $compared['mtime']]);
        self::assertSame(count($compared['diff']->rows), $compared['diff']->count('added'));
        self::assertFileDoesNotExist($this->episodeFile());
        $html = $this->html($compared);
        self::assertStringContainsString('No file yet', $html);
        self::assertStringContainsString('What this run would write', $html);
    }

    public function testAnAlbumsFileIsCompared(): void
    {
        $this->album();
        $this->insert('mediamanager_titles', ['media_title_id' => 3, 'connection_id' => 6, 'service' => 'lidarr', 'title' => 'First Light', 'studio' => 'Northlight']);

        $compared = $this->compared($this->album . '/album.nfo');

        self::assertSame('album.nfo', $compared['name']);
        self::assertSame('Northlight', self::text(self::rowsOf($compared['diff'])['Label']->after));
        self::assertStringContainsString('Lidarr', self::rowsOf($compared['diff'])['Label']->afterNote);
        self::assertFileDoesNotExist($this->album . '/album.nfo');
    }

    /** A person sees what Replace would change before choosing it, and the file stays. */
    public function testAFileSomeoneElseWroteIsComparedAsReplaceWouldWriteIt(): void
    {
        $this->sonarr();
        $theirs = '<episodedetails><title>My &lt;b&gt;cut&lt;/b&gt;</title><season>1</season><episode>1</episode><director>Ines</director></episodedetails>';
        file_put_contents($this->episodeFile(), $theirs);

        $compared = $this->compared($this->firstVideo());

        self::assertTrue($compared['theirs']);
        $rows = self::rowsOf($compared['diff']);
        self::assertSame([NfoTagChange::Changed, NfoTagChange::Removed], [$rows['Title']->change, $rows['Directors']->change]);
        self::assertSame('No source gives it', $rows['Directors']->beforeNote);
        $html = $this->html($compared);
        self::assertStringContainsString('What Replace would write', $html);
        self::assertStringContainsString('Written by someone else', $html);
        self::assertStringNotContainsString('<b>', $html, 'What another file says is text.');
        self::assertStringEqualsFile($this->episodeFile(), $theirs);
    }

    /** Replace as Compare shows it is Replace with every other option of the run, Poster Addresses among them. */
    public function testAFileSomeoneElseWroteIsComparedWithTheRunsOtherOptions(): void
    {
        $this->sonarr();
        $this->artwork = ['title' => [['type' => 'themoviedb', 'poster_path' => '/show.jpg']]];
        file_put_contents($this->seriesFile(), '<tvshow><title>Theirs</title></tvshow>');

        $compared = $this->compared($this->seriesFile(), [WriteNfoFiles::OPTION_POSTERS => true]);

        self::assertTrue($compared['theirs']);
        self::assertStringContainsString('<thumb aspect="poster">https://image.example/p/show.jpg</thumb>', $compared['plan']->bytes);
    }

    /** A server and a desktop on one share: Compare says which of them wrote the file. */
    public function testAFileAnotherInstallationWroteSaysSo(): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), NfoMark::marked(NfoXml::DECLARATION, "<tvshow>\n  <title>Firefly</title>\n</tvshow>\n", FixedInstallationId::OTHER));

        $html = $this->html($this->compared($this->seriesFile()));

        self::assertStringContainsString('Written by another Tabularr installation', $html);
        self::assertStringContainsString('What Replace would write', $html);
    }

    public function testTheOptionsOfTheRunCount(): void
    {
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'tagline' => 'Their line.']);
        $this->sonarr();
        $this->write($this->planSeries());

        self::assertSame(NfoTagChange::Same, self::rowsOf($this->compared($this->seriesFile())['diff'])['Tagline']->change);
        $left = $this->compared($this->seriesFile(), [WriteNfoFiles::OPTION_LEAVE_OUT => 'tmdb']);
        self::assertSame(NfoTagChange::Removed, self::rowsOf($left['diff'])['Tagline']->change);
        $movie = $this->compared($this->movie . '/Alien (1979).mkv', [WriteNfoFiles::OPTION_MOVIE_NAME => WriteNfoFiles::MOVIE_NAME_FOLDER]);
        self::assertSame('movie.nfo', $movie['name']);
    }

    /** The values are read again each time, because the process that answers never ends. */
    public function testALaterValueIsSeen(): void
    {
        $this->sonarr();
        $reader = $this->reader();
        $title = fn(): string => self::text(self::rowsOf(self::value($reader->read(6, $this->firstVideo()))['diff'])['Title']->after);

        self::assertSame('Serenity', $title());
        $this->exec("UPDATE mediamanager_entries SET title = 'Pilot' WHERE media_entry_id = 21");
        self::assertSame('Pilot', $title());
    }

    public function testEpisodesOfOneFileAreToldApart(): void
    {
        $this->sonarr();
        $video = $this->video('Firefly (2002) - S01E01-E02.mkv', [1, 2]);

        $labels = array_keys(self::rowsOf($this->compared($video)['diff']));

        self::assertContains('S1E1 Title', $labels);
        self::assertContains('S1E2 Title', $labels);
    }

    public function testALongValueIsShownWithoutItsWordsMarked(): void
    {
        $this->sonarr(str_repeat('word ', 300) . 'end');
        $this->write($this->planSeries());
        $this->exec('UPDATE mediamanager_titles SET summary_id = ' . $this->summary(str_repeat('other ', 300) . 'end'));

        $plot = self::rowsOf($this->compared($this->seriesFile())['diff'])['Plot'];

        self::assertSame([NfoTagChange::Changed, [], []], [$plot->change, self::marked($plot->before), self::marked($plot->after)]);
    }

    /** @return iterable<string, array{class-string, bool}> */
    public static function otherRuns(): iterable
    {
        yield 'a real run' => [WriteNfoFiles::class, false];
        yield 'a dry run of another task' => [LockMetadataInPlex::class, true];
    }

    /** @param class-string $task */
    #[DataProvider('otherRuns')]
    public function testOnlyADryRunOfTheTaskIsCompared(string $task, bool $dryRun): void
    {
        $this->sonarr();

        $read = $this->reader($task, ['dry_run' => $dryRun])->read(6, $this->firstVideo());

        self::assertTrue($read->isFailure());
        self::assertSame(NameMark::fromStars('Only a dry run of *Write NFO Files* can be compared'), $read->getMessage());
    }

    public function testARunThatIsGoneIsRefused(): void
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithNullableObject(null, TaskJob::class));

        self::assertTrue($this->readerOver($jobs)->read(6, $this->firstVideo())->isFailure());
    }

    /** The path names a video or a series of the library, and nothing else on the computer is read. */
    public function testAPathOutsideTheLibraryIsRefused(): void
    {
        $outside = dirname($this->trash) . '/Elsewhere/tvshow.nfo';
        mkdir(dirname($outside));
        file_put_contents($outside, '<tvshow><title>Secret</title></tvshow>');
        foreach ([$outside, dirname($outside) . '/x.mkv', $this->episodeFile(), '', '/', '../tvshow.nfo', $this->show . '/Season 01/../../../Elsewhere/tvshow.nfo'] as $path) {
            $read = $this->reader()->read(6, $path);

            self::assertTrue($read->isFailure(), $path);
            self::assertStringNotContainsString('Secret', $read->getMessage());
        }
    }

    public function testAFileNoRunWritesSaysWhy(): void
    {
        $this->sonarr();
        file_put_contents($this->episodeFile(), '<episodedetails><lockdata>true</lockdata></episodedetails>');
        mkdir($this->episodeFile(2));

        self::assertSame('The NFO file is locked, so no run writes it', $this->reader()->read(6, $this->firstVideo())->getMessage());
        self::assertSame('Something else is where the NFO file would be', $this->reader()->read(6, substr($this->episodeFile(2), 0, -4) . '.mkv')->getMessage());
        $this->exec('UPDATE media_titles SET title = NULL WHERE id = 2');
        self::assertSame('Nothing names it, so no NFO file would be written', $this->reader()->read(6, $this->movie . '/Alien (1979).mkv')->getMessage());
    }

    public function testTheDialogPutsEachNoteUnderItsValueAndMarksTheRunsToFold(): void
    {
        $this->sonarr();
        $this->write($this->planSeries());
        $this->exec('UPDATE mediamanager_titles SET certification = NULL');

        $html = $this->html($this->compared($this->seriesFile()));

        self::assertStringContainsString('data-fold-noun="unchanged tag|unchanged tags"', $html);
        self::assertMatchesRegularExpression('~has-gone-after"[^>]*data-kind="removed".*?nfo-diff__tag.*?No source gives it anymore.*?diff-view__gone">Removed~s', $html);
        self::assertMatchesRegularExpression('~is-same"[^>]*data-kind="same" data-kinds="same" data-run="1"~', $html);
        self::assertSame(1, preg_match_all('~nfo-diff__value">Firefly</span>\s*<span class="nfo-diff__note">From Sonarr~', $html), 'The source stands on the After side alone.');
        self::assertStringContainsString('Written by Tabularr', $html);
    }

    public function testARefusalIsTheDialogsText(): void
    {
        $html = $this->render(['diff' => null, 'name' => '', 'theirs' => false, 'found' => false, 'changed' => '', 'sources' => '', 'error' => 'The NFO file is <locked>', 'key' => '']);

        self::assertStringContainsString('The NFO file is &lt;locked&gt;', $html);
        self::assertStringNotContainsString('compare-foot', $html);
    }

    /**
     * @param array<string, mixed> $options
     * @return array{plan: NfoPlan, diff: NfoCompareDiff, name: string, theirs: bool, fills: bool, mtime: int}
     */
    private function compared(string $path, array $options = []): array
    {
        return self::value($this->reader(options: ['dry_run' => true, ...$options])->read(6, $path));
    }

    /**
     * @param class-string $task
     * @param array<string, mixed> $options
     */
    private function reader(string $task = WriteNfoFiles::class, array $options = ['dry_run' => true]): NfoCompareReader
    {
        $jobs = self::createStub(TaskJobRepository::class);
        $jobs->method('getById')->willReturn(Result::successWithNullableObject(new TaskJob(
            id               : 6,
            taskKey          : new TaskRegistry()->keyFor($task),
            status           : 'completed',
            percent          : 100,
            targetPaths      : [],
            triggerSource    : 'web',
            latestLogLine    : null,
            errorMessage     : null,
            resultTotal      : 1,
            resultEvaluated  : 1,
            resultFailed     : 0,
            resultSkipped    : 0,
            resultChanged    : 0,
            options          : $options,
            plan             : [],
            workerPid        : null,
            cancelRequestedAt: null,
            canceledAt       : null,
            queuedAt         : self::NOW,
            startedAt        : self::NOW,
            finishedAt       : self::NOW,
            createdAt        : self::NOW,
            updatedAt        : self::NOW,
        ), TaskJob::class));

        return $this->readerOver($jobs);
    }

    private function readerOver(TaskJobRepository $jobs): NfoCompareReader
    {
        return new NfoCompareReader($jobs, new TaskRegistry(), $this->targets(), $this->writer(), new MetadataProviderTitlesRegistry(['themoviedb' => $this->provider(ExternalIdScheme::Tmdb)]));
    }

    /** @param array{plan: NfoPlan, diff: NfoCompareDiff, name: string, theirs: bool, fills: bool, mtime: int} $compared */
    private function html(array $compared): string
    {
        return $this->render([
            'diff'    => $compared['diff'],
            'name'    => $compared['name'],
            'theirs'  => $compared['theirs'],
            'another' => $compared['plan']->byAnotherInstallation,
            'fills'   => $compared['fills'],
            'found'   => $compared['plan']->foundHash !== null,
            'changed' => '',
            'sources' => NfoCompareDiff::sources($compared['plan']),
            'error'   => '',
            'key'     => '6-1',
        ]);
    }

    /** @param array<string, mixed> $compare */
    private function render(array $compare): string
    {
        return new CheckedViewRenderer(self::VIEWS)->render('partials/nfo-compare-modal.php', ['compare' => $compare]);
    }

    private function firstVideo(): string
    {
        return substr($this->episodeFile(), 0, -4) . '.mkv';
    }

    /** @return array<string, NfoCompareRow> by label */
    private static function rowsOf(NfoCompareDiff $diff): array
    {
        $rows = [];
        foreach ($diff->rows as $row) {
            $rows[$row->label] = $row;
        }

        return $rows;
    }

    /** @param list<array{text: string, changed: bool}>|null $value */
    private static function text(?array $value): string
    {
        return implode('', array_column($value ?? [], 'text'));
    }

    /**
     * @param list<array{text: string, changed: bool}>|null $value
     * @return list<string>
     */
    private static function marked(?array $value): array
    {
        return array_column(array_filter($value ?? [], static fn(array $part): bool => $part['changed']), 'text');
    }
}
