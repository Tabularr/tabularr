<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Config\SettingsRegistry;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\NameMark;
use App\Library\FileUse\FileUseCause;
use App\Library\FileUse\FileUseVerdict;
use App\Library\FileUse\Probes\MtimeRecencyProbe;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Execution\History\JobFileResult;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Web\Controllers\SubtitleApplyController;
use App\Web\Http\Request;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * What Edit Subtitles says after a Move to Trash run that left subtitles where they were, over a
 * migrated library and the run's own file list, with each deferral's reason written as the batch
 * writes it from the verdict the recency check gives for a file written just now.
 */
final class SubtitleTrashWaitsDatabaseTest extends ControllerDatabaseTest
{
    private const int JOB = 77;

    public function testARunThatLeftAJustWrittenSubtitleSaysWhichAndWhenItCanMove(): void
    {
        $fresh = $this->subtitle(4, 'episode.en.srt', time());
        $this->recordRun([4 => self::deferral($this->service(MtimeRecencyProbe::class)->probe($fresh))]);

        $sentence = $this->sentence();

        $time = $this->service(DateFormatter::class)->dateAndTime((int) filemtime($fresh) + SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS)['time'] ?? '';
        self::assertNotSame('', $time);
        self::assertSame(
            NameMark::fromStars('*Move to Trash* left episode.en.srt where it is, because a program wrote it less than 2 minutes before, and Tabularr waits until a file has not changed for 2 minutes in case it is still being written. It can move to the trash from ') . $time . NameMark::fromStars(', so apply *Move to Trash* to it again then.'),
            $sentence,
        );
    }

    /**
     * Only a file the recency check held is named: one an encoder holds, one that moved, and one
     * that is gone since are not, and a run that left none says nothing.
     */
    public function testOnlyTheFilesTheRecencyCheckHeldAndThatAreStillThereAreNamed(): void
    {
        $first = $this->subtitle(4, 'episode.en.srt', time() - 30);
        $second = $this->subtitle(5, 'episode.fr.srt', time() - 200);
        $this->subtitle(6, 'episode.de.srt', time());
        $gone = $this->subtitle(7, 'episode.es.srt', time());
        $this->subtitle(8, 'episode.it.srt', time());
        $this->recordRun([
            4 => self::deferral(FileUseVerdict::inUse(MtimeRecencyProbe::SOURCE, 'modified 30 s ago, so it may still be open for writing', FileUseCause::RecentModification)),
            5 => self::deferral(FileUseVerdict::inUse(MtimeRecencyProbe::SOURCE, 'modified 100 s ago, so it may still be open for writing', FileUseCause::RecentModification)),
            6 => self::deferral(FileUseVerdict::inUse('tdarr', 'queued in Tdarr', FileUseCause::ProcessingQueue)),
            7 => self::deferral(FileUseVerdict::inUse(MtimeRecencyProbe::SOURCE, 'modified 1 s ago, so it may still be open for writing', FileUseCause::RecentModification)),
            8 => null,
        ]);
        unlink($gone);

        $sentence = $this->sentence();

        $time = $this->service(DateFormatter::class)->dateAndTime((int) filemtime($first) + SettingsRegistry::FILE_USE_HOT_WINDOW_SECONDS)['time'] ?? '';
        self::assertSame(
            NameMark::fromStars('*Move to Trash* left 2 files where they are, because a program wrote them less than 2 minutes before, and Tabularr waits until a file has not changed for 2 minutes in case it is still being written. They can move to the trash at these times, so apply *Move to Trash* to them again then: episode.en.srt from ') . $time . ', episode.fr.srt now.',
            $sentence,
        );
        self::assertFileExists($second);

        $this->db->exec('DELETE FROM "runtime"."job_listed_files"');
        self::assertSame('', $this->sentence(), 'A run that left nothing it waited for says nothing.');
    }

    public function testARequestWithNoRunIsRefused(): void
    {
        $response = $this->service(SubtitleApplyController::class)->trashWaited(new Request('GET', '/ui/subtitles/trash/waited', ['job' => 'x']));

        self::assertSame(400, $response->getStatusCode());
    }

    private function subtitle(int $fileId, string $name, int $modified): string
    {
        $path = $this->libraryPath . '/Example/' . $name;
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        touch($path, $modified);
        clearstatcache();
        $this->seedFile($fileId, 1, $path);
        $this->db->exec('UPDATE media_files SET library_id = 1');

        return $path;
    }

    /** The report the batch writes for a deferred file, from {@see \App\Tasks\Batch\Results\ProcessOutcome::deferredFor()}. */
    private static function deferral(FileUseVerdict $verdict): string
    {
        self::assertTrue($verdict->isInUse(), 'The fixture verdict defers the file.');

        return FileReport::summary('Deferred: ' . $verdict->describe())->toJson();
    }

    /** @param array<int, string|null> $reports each file's deferral report, or null for a file the run moved */
    private function recordRun(array $reports): void
    {
        $files = $this->service(JobListedFileRepository::class);
        self::assertTrue($files->seed(self::JOB, array_map(static fn(int $id): array => ['mediaFileId' => $id, 'path' => ''], array_keys($reports)))->isSuccess());
        $results = [];
        foreach ($reports as $id => $report) {
            $results[] = $report === null ? new JobFileResult($id, 'completed') : new JobFileResult($id, 'skipped', reportJson: $report);
        }
        self::assertTrue($files->resolveAll(self::JOB, $results)->isSuccess());
    }

    private function sentence(): string
    {
        $response = $this->service(SubtitleApplyController::class)->trashWaited(new Request('GET', '/ui/subtitles/trash/waited', ['job' => (string) self::JOB]));
        self::assertSame(200, $response->getStatusCode(), $response->getBody());
        $json = json_decode($response->getBody(), true);
        self::assertIsArray($json);
        $data = $json['data'] ?? null;
        self::assertIsArray($data);

        $sentence = $data['sentence'] ?? null;
        self::assertIsString($sentence);

        return $sentence;
    }
}
