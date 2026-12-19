<?php

declare(strict_types=1);

namespace Tests\Integration\Nfo;

use App\Config\Config;
use App\Config\Model\MediaKind;
use App\Config\SettingsRegistry;
use App\Connections\Registry\Connection;
use App\Core\Files\NfoWriteGate;
use App\Core\Files\WritePolicy;
use App\Core\Files\WriteRefusal;
use App\Core\Files\WriteVerdict;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Cleanup\TrashPathProvider;
use App\Library\Files\TrashCopyRepository;
use App\Library\Paths\MediaTypeClassifier;
use App\Library\Paths\TitlePathResolver;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaServer\NfoReads\NfoReadLedgers;
use App\MediaServer\NfoReads\NfoReadRun;
use App\MediaServer\NfoReads\NfoReadServers;
use App\MetadataProvider\MetadataProviderTitles;
use App\MetadataProvider\MetadataProviderTitlesRegistry;
use App\MetadataProvider\Models\ExternalIdScheme;
use App\Nfo\OtherWriters\NfoOtherWriterStatus;
use App\Nfo\Writing\NfoMark;
use App\Nfo\Writing\NfoXml;
use App\Tasks\Batch\Locking\FileMutationClaim;
use App\Tasks\Batch\Models\BatchContext;
use App\Tasks\Batch\Processors\AbstractBatchProcessor;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\MetadataChangeFact;
use App\Tasks\Batch\Results\MetadataChangeKind;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\TaskDeadline;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\Jobs\TaskQueueRepository;
use App\Tasks\User\Metadata\WriteNfoFiles;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\FileTransferFactory;
use Tests\Support\FixedInstallationId;
use Tests\Support\NfoWriterDatabaseTest;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\BuildsLaunchDoors;
use Tests\Support\Tasks\ProvidesDeniedMutationClaim;

/** One row for each video and each series file, a reason for every file left alone, and a dry run that writes nothing. */
final class WriteNfoFilesTest extends NfoWriterDatabaseTest
{
    use BuildsLaunchDoors;
    use ProvidesDeniedMutationClaim;
    /** The titles the test holds back as matched only by search, or null for none. */
    private ?\Tests\Support\MetadataProvider\FixedSearchMatchHolds $searchMatchHolds = null;

    private bool $readOnly = false;

    private int $asked = 0;

    /** @var list<array<array-key, mixed>> */
    private array $recordedCopies = [];

    /** @var list<Connection> The media servers that hold every title. */
    private array $servers = [];

    public function testTheTaskWritesBesideItsFilesAndCallsTheChangeWritten(): void
    {
        $definition = new TaskRegistry()->get(new TaskRegistry()->keyFor(WriteNfoFiles::class));
        self::assertNotNull($definition);

        self::assertSame(TaskResultProfile::Metadata, $definition->getResultProfile());
        self::assertTrue($definition->writesFiles());
        self::assertTrue($definition->mutatesFiles(), 'It rewrites its own files and may replace others.');
    }

    /**
     * The file name option is for movies alone, because a series always gets tvshow.nfo and each
     * episode the name of its video, because a player reads no other names for them. Its label and
     * its description say so.
     */
    public function testTheFileNameOptionSaysItIsForMoviesAlone(): void
    {
        $definition = new TaskRegistry()->get(new TaskRegistry()->keyFor(WriteNfoFiles::class));
        self::assertNotNull($definition);
        $option = Cast::toStringKeyedArray(array_column($definition->getOptionsSchema(), null, 'key')[WriteNfoFiles::OPTION_MOVIE_NAME] ?? []);

        self::assertSame('NFO File Name for Movies', $option['label'] ?? null);
        self::assertStringContainsString('tvshow.nfo', Cast::toString($option['description'] ?? ''));
        self::assertStringContainsString('does not change a series', Cast::toString($option['description'] ?? ''));
    }

    public function testASeriesFileComesBeforeTheFirstOfItsVideos(): void
    {
        $task = $this->task();
        $first = substr($this->episodeFile(1), 0, -4) . '.mkv';
        $second = substr($this->episodeFile(2), 0, -4) . '.mkv';
        $movie = $this->movie . '/Alien (1979).mkv';

        self::assertSame([$movie, $this->seriesFile(), $first, $second], $task->narrowFoundFiles([$movie, $first, $second]));
        self::assertSame(1, $this->asked, 'The media managers are asked whether they write the same files.');
        self::assertSame(basename(dirname($this->seriesFile())), $task->rowSubject($this->seriesFile()), 'The series file\'s row names the series.');
        self::assertSame('', $task->rowSubject($first), 'A video\'s row stands for its video.');
        self::assertNull($task->settlePath($first));
        self::assertSame([$movie], $task->narrowFoundFiles([$movie]));
        self::assertNull($task->settlePath($this->seriesFile()), 'A run starts without the files of the one before.');
    }

    /** A run that narrows two buffers takes the files one call takes, and asks the media managers once. */
    public function testTwoBuffersTakeTheFilesOfOneCallAndAskTheManagersOnce(): void
    {
        $first = substr($this->episodeFile(1), 0, -4) . '.mkv';
        $second = substr($this->episodeFile(2), 0, -4) . '.mkv';
        $movie = $this->movie . '/Alien (1979).mkv';
        $whole = $this->task()->narrowFoundFiles([$movie, $first, $second]);
        $this->asked = 0;
        $task = $this->task();
        $task->beginNarrowing();
        $buffers = [...$task->narrowBuffer([$movie, $first]), ...$task->narrowBuffer([$second]), ...$task->filesAfterNarrowing()];

        self::assertSame($whole, $buffers);
        self::assertSame(1, $this->asked, 'The media managers are asked once in the run.');
        self::assertSame(basename(dirname($this->seriesFile())), $task->rowSubject($this->seriesFile()));
    }

    /** An album's tracks are no rows, and its file is one, once. */
    public function testAnAlbumsFileTakesThePlaceOfItsTracks(): void
    {
        $this->album();
        $second = $this->track(2, ['album' => 'First Light']);
        $this->insert('mediamanager_titles', ['media_title_id' => 3, 'connection_id' => 6, 'service' => 'lidarr', 'title' => 'First Light', 'year' => 2001, 'studio' => 'Northlight']);
        $task = $this->task();
        $albumFile = $this->album . '/album.nfo';

        self::assertSame([$this->movie . '/Alien (1979).mkv', $albumFile], $task->narrowFoundFiles([$this->movie . '/Alien (1979).mkv', $this->album . '/01.flac', $second]));
        $outcome = $task->settlePath($albumFile);
        self::assertSame(ItemResolution::Evaluated, $outcome?->resolution);
        self::assertSame('Wrote album.nfo with 6 tags', self::report($outcome)->summary);
        self::assertStringContainsString('<label>Northlight</label>', (string) file_get_contents($albumFile));
        self::assertSame('Its NFO file says this already', self::report($task->settlePath($albumFile))->summary);
    }

    public function testAFolderOfSeveralAlbumsAndALooseTrackGetNone(): void
    {
        $this->album();
        $this->track(2, ['album' => 'Second Light']);
        $task = $this->task();
        $loose = dirname($this->album) . '/Loose.flac';
        file_put_contents($loose, 'audio');

        self::assertSame([$this->album . '/album.nfo', $loose], $task->narrowFoundFiles([$this->album . '/01.flac', $loose]));
        self::assertSame(['Its folder holds more than one album', ItemResolution::Skipped], [self::report($task->settlePath($this->album . '/album.nfo'))->summary, $task->settlePath($this->album . '/album.nfo')?->resolution]);
        self::assertFileDoesNotExist($this->album . '/album.nfo');
        self::assertSame('It has no album folder of its own', $this->outcome($task, $loose)->report?->summary);
    }

    public function testASeriesAndItsEpisodesAreWritten(): void
    {
        $this->sonarr();
        $task = $this->task();
        $video = substr($this->episodeFile(), 0, -4) . '.mkv';
        $task->narrowFoundFiles([$video]);

        $outcome = $task->settlePath($this->seriesFile());
        self::assertNotNull($outcome);
        self::assertTrue($outcome->changed);
        self::assertSame([MetadataChangeKind::SidecarWritten], array_map(static fn(MetadataChangeFact $fact): MetadataChangeKind => $fact->kind, $outcome->metadataChanges));
        self::assertSame([$this->seriesFile()], array_map(static fn(MetadataChangeFact $fact): string => $fact->path, $outcome->metadataChanges), 'The task monitor opens the file by the path the run recorded.');
        self::assertMatchesRegularExpression('/^Wrote tvshow\.nfo with \d+ tags$/', $outcome->report->summary ?? '');
        self::assertEquals(
            \App\Library\Files\WrittenStamp::ofFile($this->seriesFile()),
            $outcome->report?->written,
            'The row of a tvshow.nfo stands for no library file, so its report keeps the time and size the Written File dialog compares with.',
        );
        self::assertSame('Sources', self::report($outcome)->details[0]->label);
        self::assertSame(['Sonarr'], array_column(self::report($outcome)->details[0]->items, 'text'));

        $episode = $this->outcome($task, $video);
        self::assertTrue($episode->changed);
        self::assertFileExists($this->episodeFile());
        self::assertMatchesRegularExpression('/^Wrote the file with \d+ tags$/', $episode->report->summary ?? '');

        self::assertSame('Its NFO file says this already', $this->outcome($task, $video)->report->summary ?? '');
        self::assertSame(ItemResolution::Evaluated, $task->settlePath($this->seriesFile())?->resolution);

        $this->exec("UPDATE mediamanager_entries SET title = 'Pilot' WHERE media_entry_id = 21");
        $task->narrowFoundFiles([$video]);
        $changed = $this->outcome($task, $video);
        self::assertSame('Changed Title', $changed->report->summary ?? '');
        self::assertSame(['Changed', ['Title']], [self::report($changed)->details[0]->label, array_column(self::report($changed)->details[0]->items, 'text')]);
        self::assertSame(['', ''], [self::report($episode)->code, self::report($changed)->code], 'Compare stays with the dry run.');

        $this->exec("UPDATE mediamanager_titles SET title = 'Serenity', certification = NULL, studio = 'Universal', status = NULL");
        $task->narrowFoundFiles([$video]);
        self::assertSame('Changed 4 tags', self::report($task->settlePath($this->seriesFile()))->summary, 'More than three are counted, and the details name them.');
    }

    /**
     * A title whose only match is one TMDB found by searching its name writes no NFO file, for the
     * series or its episodes, and says that the match must be confirmed first and where.
     */
    public function testATitleMatchedOnlyBySearchWritesNothingUntilItsMatchIsConfirmed(): void
    {
        $this->sonarr();
        $this->searchMatchHolds = new \Tests\Support\MetadataProvider\FixedSearchMatchHolds([1 => ['TMDB']]);
        $task = $this->task();
        $video = substr($this->episodeFile(), 0, -4) . '.mkv';
        $task->narrowFoundFiles([$video]);

        $series = self::report($task->settlePath($this->seriesFile()));
        $episode = self::report($this->outcome($task, $video));

        foreach ([$series, $episode] as $report) {
            self::assertSame('The title\'s TMDB match must be confirmed first', $report->summary);
            self::assertSame(\App\MetadataProvider\SearchMatchHolds::CONFIRM_WHERE, $report->details[0]->text);
        }
        self::assertFileDoesNotExist($this->seriesFile());
        self::assertFileDoesNotExist($this->episodeFile());
        self::assertSame([1], array_values(array_unique($this->searchMatchHolds->asked)), 'The series is asked about once a run.');
    }

    public function testADryRunWritesNothingAndSaysWhatItWould(): void
    {
        $this->sonarr();
        $task = $this->task(dryRun: true);
        $video = substr($this->episodeFile(), 0, -4) . '.mkv';
        $task->narrowFoundFiles([$video]);
        $changes = $this->db->querySingle('SELECT total_changes()');

        $series = $task->settlePath($this->seriesFile());
        $episode = $this->outcome($task, $video);

        self::assertTrue($series?->wouldChange && $episode->wouldChange);
        self::assertStringStartsWith('Would write tvshow.nfo with ', $series->report->summary ?? '');
        self::assertStringStartsWith('Would write the file with ', $episode->report->summary ?? '');
        self::assertSame([FileReport::CODE_NFO_COMPARE, FileReport::CODE_NFO_COMPARE], [self::report($series)->code, self::report($episode)->code]);
        self::assertFileDoesNotExist($this->seriesFile());
        self::assertFileDoesNotExist($this->episodeFile());
        self::assertSame($changes, $this->db->querySingle('SELECT total_changes()'));
    }

    public function testAFileLeftAloneSaysWhy(): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), '<tvshow><title>Theirs</title></tvshow>');
        file_put_contents($this->episodeFile(), '<episodedetails><lockdata>true</lockdata></episodedetails>');
        mkdir($this->episodeFile(2));
        $task = $this->task();
        $videos = [substr($this->episodeFile(1), 0, -4) . '.mkv', substr($this->episodeFile(2), 0, -4) . '.mkv'];
        $task->narrowFoundFiles($videos);

        self::assertSame(['Its NFO file was written by someone else', ItemResolution::Skipped], [self::report($task->settlePath($this->seriesFile()))->summary, $task->settlePath($this->seriesFile())?->resolution]);
        file_put_contents($this->seriesFile(), NfoMark::marked(NfoXml::DECLARATION, "<tvshow>\n  <title>Firefly</title>\n</tvshow>\n", FixedInstallationId::OTHER));
        self::assertSame('Another Tabularr installation wrote its NFO file', self::report($task->settlePath($this->seriesFile()))->summary);
        self::assertSame(['Its NFO file is locked', 'Something else is where its NFO file would be'], array_map(fn(string $video): string => $this->outcome($task, $video)->report->summary ?? '', $videos));

        $this->insert('media_items', ['id' => 70, 'media_title_id' => 1, 'kind' => 'media']);
        $this->insert('media_title_extras', ['id' => 71, 'media_title_id' => 2, 'extra_key' => 'trailer']);
        $this->insert('media_items', ['id' => 71, 'media_title_id' => 2, 'kind' => 'extra', 'extra_key' => 'trailer', 'media_title_extra_id' => 71]);
        self::assertSame('It has no season and episode number', $this->outcome($task, $this->mediaFile(70, $this->show . '/Season 01/Extra.mkv'))->report->summary ?? '');
        self::assertSame('It is not a movie or an episode', $this->outcome($task, $this->mediaFile(71, $this->movie . '/Trailer.mkv'))->report->summary ?? '');

        $this->exec("UPDATE media_titles SET title = NULL WHERE id = 2");
        self::assertSame('Nothing names it', $this->outcome($task, $this->movie . '/Alien (1979).mkv')->report->summary ?? '');
    }

    /** A person can see what Replace would change before choosing it, in a dry run alone. */
    public function testAFileSomeoneElseWroteIsComparedInADryRun(): void
    {
        $this->sonarr();
        file_put_contents($this->seriesFile(), '<tvshow><title>Theirs</title></tvshow>');
        file_put_contents($this->episodeFile(), '<episodedetails><lockdata>true</lockdata></episodedetails>');
        $video = substr($this->episodeFile(), 0, -4) . '.mkv';
        foreach ([[true, FileReport::CODE_NFO_COMPARE], [false, '']] as [$dryRun, $code]) {
            $task = $this->task(dryRun: $dryRun);
            $task->narrowFoundFiles([$video]);

            self::assertSame($code, self::report($task->settlePath($this->seriesFile()))->code);
            self::assertSame('', self::report($this->outcome($task, $video))->code, 'No run writes a locked file.');
        }
    }

    public function testAReplacedFileIsRecordedInTheTrash(): void
    {
        $this->sonarr();
        foreach ([$this->seriesFile() => 'tvshow', $this->episodeFile() => 'episodedetails'] as $path => $root) {
            file_put_contents($path, "<{$root}><title>Theirs</title><season>1</season><episode>1</episode></{$root}>");
        }
        $task = $this->task([WriteNfoFiles::OPTION_OTHERS => WriteNfoFiles::OTHERS_REPLACE]);
        $video = substr($this->episodeFile(), 0, -4) . '.mkv';
        $task->narrowFoundFiles([$video]);

        $series = $task->settlePath($this->seriesFile());
        self::assertSame('Replaced the file someone else wrote', self::report($series)->summary);
        self::assertSame([['replaced', $this->seriesFile()]], array_map(static fn(array $copy): array => [$copy['role'], $copy['original_path']], $this->recordedCopies));

        $item = $this->item($video);
        self::assertTrue($task->processItem($item)->isSuccess());
        $copies = $item->getItemDataValue('__trash_files');
        self::assertSame([['replaced', $this->episodeFile()]], array_map(static fn(mixed $copy): array => is_array($copy) ? [$copy['role'], $copy['original_path']] : [], is_array($copies) ? $copies : []));
        self::assertCount(2, glob($this->trash . '/*') ?: []);
    }

    /** A rename, a conversion, or any other run that holds the video keeps its file from being written. */
    public function testAVideoAnotherRunHoldsGetsNoFile(): void
    {
        $this->sonarr();
        $task = $this->task();
        $item = $this->item(substr($this->episodeFile(), 0, -4) . '.mkv');
        $this->denyMutation($task, $item);

        self::assertTrue($task->processItem($item)->isFailureOrNoOp());
        self::assertFileDoesNotExist($this->episodeFile());
    }

    /** A sync with Sonarr can put the video on another episode while the run waits for the file, and the NFO file is of that one. */
    public function testAVideoPutOnAnotherEpisodeWhileTheRunWaitsGetsTheFileOfThatEpisode(): void
    {
        $this->sonarr();
        $task = $this->task();
        $item = $this->item(substr($this->episodeFile(), 0, -4) . '.mkv');
        $queue = self::createStub(TaskQueueRepository::class);
        $queue->method('tryClaimFileForProcessing')->willReturnCallback(function (): Result {
            $this->exec('UPDATE media_entries SET number = number + 40 WHERE id IN (SELECT media_entry_id FROM media_entry_items)');

            return Result::successWithBool(true);
        });
        $batch = new BatchContext([$item]);
        $batch->setFileMutationClaim(new FileMutationClaim($queue, FileTransferFactory::silentLogger(), 82, new TaskDeadline(new SettableMonotonicClock())));
        (new \ReflectionProperty(AbstractBatchProcessor::class, 'currentBatch'))->setValue($task, $batch);
        $before = (int) $this->db->querySingle('SELECT me.number FROM media_entries me JOIN media_entry_items mei ON mei.media_entry_id = me.id');

        $result = $task->processItem($item);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertStringContainsString('<episode>' . ($before + 40) . '</episode>', (string) file_get_contents($this->episodeFile()));
    }

    public function testAReadOnlyLibraryKeepsItsSeriesFile(): void
    {
        $this->sonarr();
        $this->readOnly = true;
        $task = $this->task();
        $task->narrowFoundFiles([substr($this->episodeFile(), 0, -4) . '.mkv']);

        $outcome = $task->settlePath($this->seriesFile());
        self::assertTrue($outcome?->readOnly);
        self::assertSame('Library access is read only.', $outcome->report->summary ?? '');
        self::assertFileDoesNotExist($this->seriesFile());
    }

    public function testAPlexmatchThatNamesEpisodesIsSaid(): void
    {
        $this->sonarr();
        file_put_contents($this->show . '/.plexmatch', "# by Tabularr\nep: 01: Season 01/x.mkv\n");
        $task = $this->task(dryRun: true);
        $task->narrowFoundFiles([substr($this->episodeFile(), 0, -4) . '.mkv']);

        self::assertStringContainsString('because its .plexmatch names episodes', self::report($task->settlePath($this->seriesFile()))->toLogLine());
    }

    public function testAProviderLeftOutIsNamedByItsIds(): void
    {
        $this->insert('metadataprovider_titles', ['id' => 7, 'media_title_id' => 1, 'connection_id' => 4, 'service' => 'themoviedb', 'provider_id' => '1437', 'match_kind' => 'source_id', 'title' => 'Firefly TMDB', 'tagline' => 'Their line.']);
        $task = $this->task([WriteNfoFiles::OPTION_LEAVE_OUT => 'tmdb']);
        $task->narrowFoundFiles([substr($this->episodeFile(), 0, -4) . '.mkv']);
        self::assertSame('Wrote tvshow.nfo with 2 tags', self::report($task->settlePath($this->seriesFile()))->summary);
        self::assertStringNotContainsString('Their line', (string) file_get_contents($this->seriesFile()));
    }

    public function testTheMediaServersAreLeftEachTitleTheRunWroteFor(): void
    {
        $this->sonarr();
        $this->servers = [new Connection('plex-1', 'Office Plex', 'plex', true, 'http://plex', 32400, false, '', 'token', '')];
        $task = $this->task();
        $videos = [substr($this->episodeFile(1), 0, -4) . '.mkv', substr($this->episodeFile(2), 0, -4) . '.mkv'];
        $task->narrowFoundFiles($videos);
        $task->settlePath($this->seriesFile());
        foreach ($videos as $video) {
            $this->outcome($task, $video);
        }
        self::assertSame([], $this->owed(), 'The run holds its ledger until it is over.');
        $task->afterRun();

        self::assertSame('Office Plex is asked to read the files of 1 title now that the run is over.', $task->closingNote());
        self::assertSame([$this->show => ['id' => 1, 'kind' => 'series', 'folder' => $this->show, 'files' => [$this->seriesFile(), $this->episodeFile(1), $this->episodeFile(2)]]], $this->owed());
    }

    public function testARunThatWritesNothingAsksNothing(): void
    {
        $this->sonarr();
        $this->servers = [new Connection('plex-1', 'Office Plex', 'plex', true, 'http://plex', 32400, false, '', 'token', '')];
        $video = substr($this->episodeFile(), 0, -4) . '.mkv';
        foreach ([[[], true], [[WriteNfoFiles::OPTION_REFRESH => false], false]] as [$options, $dryRun]) {
            $task = $this->task($options, dryRun: $dryRun);
            $task->narrowFoundFiles([$video]);
            $outcome = $task->settlePath($this->seriesFile());
            self::assertTrue($outcome !== null && ($outcome->wouldChange || $outcome->changed));
            $task->afterRun();
            self::assertSame('', $task->closingNote());
        }
        self::assertSame([], $this->owed(), 'A dry run and a run told not to ask leave nothing.');

        $task = $this->task();
        $task->narrowFoundFiles([$video]);
        self::assertSame(ItemResolution::Evaluated, $task->settlePath($this->seriesFile())?->resolution, 'The file says this already.');
        $task->afterRun();
        self::assertSame('', $task->closingNote());
        self::assertSame([], $this->owed());
    }

    public function testRewriteOwnFilesOnlyWritesNoOtherFile(): void
    {
        $this->sonarr();
        $first = substr($this->episodeFile(1), 0, -4) . '.mkv';
        $second = substr($this->episodeFile(2), 0, -4) . '.mkv';
        $movie = $this->movie . '/Alien (1979).mkv';
        $task = $this->task();
        $task->narrowFoundFiles([$first]);
        $task->settlePath($this->seriesFile());
        $this->outcome($task, $first);
        file_put_contents($this->episodeFile(2), '<episodedetails><title>Theirs</title><season>1</season><episode>2</episode></episodedetails>');

        $own = $this->task([WriteNfoFiles::OPTION_OWN_ONLY => true, WriteNfoFiles::OPTION_OTHERS => WriteNfoFiles::OTHERS_REPLACE]);
        self::assertSame([$this->seriesFile(), $first], $own->narrowFoundFiles([$movie, $first, $second]), 'A run over every library opens no other file.');
        self::assertSame('Tabularr did not write its NFO file', $this->outcome($own, $second)->report->summary ?? '', 'Not even under Replace.');
        self::assertSame('Tabularr did not write its NFO file', $this->outcome($own, $movie)->report->summary ?? '');
        self::assertFileDoesNotExist($this->movie . '/Alien (1979).nfo');
        self::assertStringContainsString('Theirs', (string) file_get_contents($this->episodeFile(2)));

        $this->exec("UPDATE mediamanager_entries SET title = 'Pilot' WHERE media_entry_id = 21");
        self::assertSame('Changed Title', $this->outcome($own, $first)->report->summary ?? '');
    }

    /**
     * After a reinstall the database knows no file, so a library path that holds none it recorded has the marks of
     * its files read: the files the earlier installation of this home wrote are kept current, and no other.
     */
    public function testRewriteOwnFilesOnlyFindsTheFilesOfAnEarlierInstallationOfThisHome(): void
    {
        $this->sonarr();
        $first = substr($this->episodeFile(1), 0, -4) . '.mkv';
        $second = substr($this->episodeFile(2), 0, -4) . '.mkv';
        $task = $this->task();
        $task->narrowFoundFiles([$first]);
        $task->settlePath($this->seriesFile());
        $this->outcome($task, $first);
        file_put_contents($this->episodeFile(2), '<episodedetails><title>Theirs</title><season>1</season><episode>2</episode></episodedetails>');
        $this->exec('DELETE FROM nfo_files');
        $this->installation = FixedInstallationId::OTHER;

        $own = $this->task([WriteNfoFiles::OPTION_OWN_ONLY => true]);
        self::assertSame([$this->seriesFile(), $first], $own->narrowFoundFiles([$first, $second]));
        self::assertSame('Wrote the file again, with the same tags', $this->outcome($own, $first)->report->summary ?? '', 'It takes the new name.');
        file_put_contents($this->episodeFile(2), NfoMark::marked(NfoXml::DECLARATION, "<episodedetails>
  <season>1</season>
  <episode>2</episode>
</episodedetails>
", FixedInstallationId::OTHER, FixedInstallationId::PLACE));
        self::assertSame([$this->seriesFile(), $first], $this->task([WriteNfoFiles::OPTION_OWN_ONLY => true])->narrowFoundFiles([$first, $second]), 'Once the database knows a file of the path, it opens no other.');

        $this->place = FixedInstallationId::OTHER_PLACE;
        self::assertSame([], $this->task([WriteNfoFiles::OPTION_OWN_ONLY => true])->narrowFoundFiles([$second]), 'Another home reads its own marks alone.');
    }

    /** No server is asked of an album, and Rewrite Own Files Only keeps to the album files Tabularr wrote. */
    public function testAnAlbumIsAskedOfNoServerAndKeepsToItsOwnFile(): void
    {
        $this->album();
        $this->insert('mediamanager_titles', ['media_title_id' => 3, 'connection_id' => 6, 'service' => 'lidarr', 'title' => 'First Light', 'studio' => 'Northlight']);
        $this->servers = [new Connection('jellyfin-1', 'Attic', 'jellyfin', true, 'http://jf', 8096, false, '', 'key', '')];
        $track = $this->album . '/01.flac';
        $albumFile = $this->album . '/album.nfo';

        self::assertSame([], $this->task([WriteNfoFiles::OPTION_OWN_ONLY => true])->narrowFoundFiles([$track]), 'Tabularr wrote no album file yet.');

        $task = $this->task();
        $task->narrowFoundFiles([$track]);
        self::assertSame('Wrote album.nfo with 5 tags', self::report($task->settlePath($albumFile))->summary);
        $task->afterRun();
        self::assertSame('', $task->closingNote());
        self::assertSame([], $this->owed());

        $this->exec("UPDATE mediamanager_titles SET studio = 'Southlight' WHERE media_title_id = 3");
        $own = $this->task([WriteNfoFiles::OPTION_OWN_ONLY => true]);
        self::assertSame([$albumFile], $own->narrowFoundFiles([$track]));
        self::assertSame('Changed Label and Studio', self::report($own->settlePath($albumFile))->summary);
    }

    /**
     * While Allow Tabularr to Write NFO Files is off, no way of starting the task changes an NFO file: every
     * launch door refuses before a job exists, a job queued while the switch was on refuses when the worker
     * starts it, and a run that reaches the files anyway writes, fills, replaces, and copies none, under
     * every answer of Files Written by Others.
     */
    public function testWhileTheSwitchIsOffNoWayOfStartingTheTaskChangesAnNfoFile(): void
    {
        $this->sonarr();
        $video = substr($this->episodeFile(), 0, -4) . '.mkv';
        $movieVideo = $this->movie . '/Alien (1979).mkv';
        $first = $this->task();
        $first->narrowFoundFiles([$video, $movieVideo]);
        self::assertTrue($first->settlePath($this->seriesFile())?->changed);
        self::assertTrue($this->outcome($first, $video)->changed, 'Tabularr wrote its files while the switch was on.');
        $first->afterRun();
        file_put_contents($this->movie . '/Alien (1979).nfo', "<movie>\n  <title>Theirs</title>\n</movie>\n");
        $this->exec("UPDATE mediamanager_entries SET title = 'Pilot' WHERE media_entry_id = 21");
        $this->exec("UPDATE mediamanager_titles SET title = 'Firefly Again' WHERE media_title_id = 1");
        $before = $this->tree();
        $this->nfoWriting = false;
        $key = new TaskRegistry()->keyFor(WriteNfoFiles::class);

        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key !== NfoWriteGate::SETTING && SettingsRegistry::defaultBool($key));
        foreach (self::launchInputs($key, [$video, $movieVideo]) as $door => $input) {
            $launched = $this->launchHandler($config, [dirname($this->show), dirname($this->movie)])->launch($input);
            self::assertTrue($launched->isFailure(), $door);
            self::assertSame(NfoWriteGate::taskRefusal('Write NFO Files'), $launched->getMessage(), $door);
        }
        self::assertSame([], $this->createdJobs, 'No door created a job.');

        foreach ([WriteNfoFiles::OTHERS_LEAVE, WriteNfoFiles::OTHERS_FILL, WriteNfoFiles::OTHERS_REPLACE] as $others) {
            $task = $this->task([WriteNfoFiles::OPTION_OTHERS => $others, WriteNfoFiles::OPTION_ID_CHANGES => true]);
            $prepared = $task->prepareDiscovery();
            self::assertTrue($prepared->isFailure(), 'The worker starts no run under ' . $others);
            self::assertSame(NfoWriteGate::taskRefusal('Write NFO Files'), $prepared->getMessage());

            $task->narrowFoundFiles([$video, $movieVideo]);
            $task->settlePath($this->seriesFile());
            foreach ([$video, $movieVideo] as $path) {
                $processed = $task->processItem($this->item($path));
                $outcome = $processed->isSuccess() ? $processed->getValue() : null;
                self::assertFalse($outcome instanceof ProcessOutcome && $outcome->changed, $path . ' under ' . $others);
            }
            $task->afterRun();
        }

        self::assertSame($before, $this->tree(), 'No file changed, and nothing went to the trash.');
    }

    /**
     * Every file under the library folders and the trash, with the hash of its bytes.
     *
     * @return array<string, string>
     */
    private function tree(): array
    {
        $files = [];
        $root = dirname($this->trash);
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[str_replace('\\', '/', $file->getPathname())] = hash_file('xxh128', $file->getPathname()) ?: '';
            }
        }
        ksort($files);

        return $files;
    }

    private function outcome(WriteNfoFiles $task, string $video): ProcessOutcome
    {
        $result = $task->processItem($this->item($video));
        $value = self::value($result);
        self::assertInstanceOf(ProcessOutcome::class, $value);
        self::assertInstanceOf(FileReport::class, $value->report);

        return $value;
    }

    private static function report(?ProcessOutcome $outcome): FileReport
    {
        self::assertInstanceOf(FileReport::class, $outcome?->report);

        return $outcome->report;
    }

    private function item(string $video): TaskRunFile
    {
        $item = new TaskRunFile($video);
        $item->setDbIdentityResolver(static fn(): array => ['media_file_id' => 1]);

        return $item;
    }

    /** @param array<string, mixed> $options */
    private function task(array $options = [], bool $dryRun = false): WriteNfoFiles
    {
        $titles = self::createStub(TitlePathResolver::class);
        $titlePath = fn(string $path): string => match (true) {
            str_starts_with($path, $this->show . '/')  => $this->show,
            str_starts_with($path, $this->album . '/') => $this->album,
            str_contains($path, '/Music/')             => $path,
            default                                    => $this->movie,
        };
        $titles->method('getTitlePath')->willReturnCallback($titlePath);
        $titles->method('getTitlePathBelowRoot')->willReturnCallback(static fn(string $path): string => basename($titlePath($path)));
        $kinds = self::createStub(MediaTypeClassifier::class);
        $kinds->method('getMediaKind')->willReturnCallback(fn(string $path): MediaKind => match (true) {
            str_starts_with($path, $this->show . '/') => MediaKind::Series,
            str_contains($path, '/Music/')            => MediaKind::Music,
            default                                   => MediaKind::Movie,
        });
        $policy = self::createStub(WritePolicy::class);
        $verdict = fn(): WriteVerdict => $this->readOnly ? WriteVerdict::refused(WriteRefusal::GlobalReadOnly, 'Library access is read only.') : WriteVerdict::allowed();
        $policy->method('verdictFor')->willReturnCallback($verdict);
        $policy->method('placementVerdictFor')->willReturnCallback($verdict);
        $managers = self::createStub(NfoOtherWriterStatus::class);
        $managers->method('ask')->willReturnCallback(function (): array {
            $this->asked++;

            return [];
        });
        $trash = self::createStub(TrashPathProvider::class);
        $trash->method('toTrashRelative')->willReturnArgument(0);
        $copies = self::createStub(TrashCopyRepository::class);
        $copies->method('record')->willReturnCallback(function (int $mediaFileId, int $jobId, string $taskKey, string $sourcePath, array $entries): Result {
            $this->recordedCopies = array_values(array_filter($entries, is_array(...)));

            return Result::successWithInt(1);
        });
        $provider = self::createStub(MetadataProviderTitles::class);
        $provider->method('idScheme')->willReturn(ExternalIdScheme::Tmdb);
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => $dryRun]));
        $config->method('settingBool')->willReturnCallback(fn(string $key): bool => $key === NfoWriteGate::SETTING ? $this->nfoWriting : SettingsRegistry::defaultBool($key));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);

        return new WriteNfoFiles(
            $config,
            $this->logger,
            new ResultHandler($this->logger),
            $titles,
            $kinds,
            $this->targets(),
            $this->writer(),
            $policy,
            new MetadataProviderTitlesRegistry(['themoviedb' => $provider]),
            $trash,
            $copies,
            $managers,
            new TaskRegistry(),
            $taskOptions,
            new NfoReadRun($this->ledgers(), $this->readServers()),
            $this->written(),
            $this->searchMatchHolds ?? \Tests\Support\MetadataProvider\FixedSearchMatchHolds::none(),
        );
    }

    private function ledgers(): NfoReadLedgers
    {
        return new NfoReadLedgers($this->trash . '/../nfo-reads', $this->logger);
    }

    private function readServers(): NfoReadServers
    {
        $servers = self::createStub(NfoReadServers::class);
        $servers->method('covering')->willReturnCallback(fn(): array => $this->servers);

        return $servers;
    }

    /**
     * What the runs left the media servers, by title folder.
     *
     * @return array<string, array{id: int, kind: string, folder: string, files: list<string>}>
     */
    private function owed(): array
    {
        $titles = [];
        foreach (glob($this->trash . '/../nfo-reads/*.ledger') ?: [] as $file) {
            touch($file, time() - 60);
        }
        foreach ($this->ledgers()->over() as $ledger) {
            $titles += $ledger->contents()['titles'];
            $ledger->release();
        }

        return $titles;
    }
}
