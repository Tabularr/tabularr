<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Controllers;

use App\Core\Utils\NameMark;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\History\JobFileResult;
use App\Tasks\Execution\History\JobListedFileRepository;
use App\Tasks\SubtitleApply\ChangedFilesNote;
use App\Web\Controllers\SubtitleApplyController;
use App\Web\Http\Request;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * What Edit Subtitles says in a toast after a run it started left files because they changed
 * after the dialog read them, over a migrated library and the run's own file list, with each
 * file's reason written as the task writes it.
 */
final class SubtitleChangedFilesDatabaseTest extends ControllerDatabaseTest
{
    private const int JOB = 78;

    public function testARunThatLeftAChangedFileNamesItAndSaysToOpenItAgain(): void
    {
        $this->subtitle(4, 'episode.en.srt');
        $this->subtitle(5, 'episode.fr.srt');
        $this->recordRun([
            4 => TaskSkip::of(ChangedFilesNote::REASON, file: 'episode.en.srt')->report()->toJson(),
            5 => null,
        ]);

        self::assertSame(
            NameMark::fromStars('The file episode.en.srt changed after *Edit Subtitles* read it, so it was left as it is. Open it in *Edit Subtitles* again.'),
            $this->sentence(),
        );
    }

    /** A file the run left for another reason is not named, and a run that left none says nothing. */
    public function testOnlyTheFilesThatChangedAreNamed(): void
    {
        $this->subtitle(4, 'episode.en.srt');
        $this->subtitle(5, 'episode.fr.srt');
        $this->subtitle(6, 'episode.de.srt');
        $this->recordRun([
            4 => TaskSkip::of(ChangedFilesNote::REASON, file: 'episode.en.srt')->report()->toJson(),
            5 => TaskSkip::of('Not named by the plan')->report()->toJson(),
            6 => TaskSkip::of(ChangedFilesNote::REASON, file: 'episode.de.srt')->report()->toJson(),
        ]);

        self::assertSame(
            NameMark::fromStars('The files episode.en.srt and episode.de.srt changed after *Edit Subtitles* read them, so they were left as they are. Open them in *Edit Subtitles* again.'),
            $this->sentence(),
        );

        $this->db->exec('DELETE FROM "runtime"."job_listed_files"');
        self::assertSame('', $this->sentence(), 'A run that left no changed file says nothing.');
    }

    public function testARequestWithNoRunIsRefused(): void
    {
        $response = $this->service(SubtitleApplyController::class)->changedFiles(new Request('GET', '/ui/subtitles/changed', ['job' => 'x']));

        self::assertSame(400, $response->getStatusCode());
    }

    private function subtitle(int $fileId, string $name): void
    {
        $path = $this->libraryPath . '/Example/' . $name;
        file_put_contents($path, "1\n00:00:01,000 --> 00:00:02,000\nHello\n");
        $this->seedFile($fileId, 1, $path);
        $this->db->exec('UPDATE media_files SET library_id = 1');
    }

    /** @param array<int, string|null> $reports each file's skip report, or null for a file the run wrote */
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
        $response = $this->service(SubtitleApplyController::class)->changedFiles(new Request('GET', '/ui/subtitles/changed', ['job' => (string) self::JOB]));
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
