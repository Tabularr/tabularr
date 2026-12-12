<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\SubtitleChecks;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleListing;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleReason;
use App\MediaProcessing\Subtitles\Checks\NewSubtitleSource;
use App\MediaProcessing\Subtitles\Speech\SpeechCheck;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckRow;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSetting;
use App\MediaProcessing\Subtitles\Speech\SpeechCheckSubject;
use App\Tasks\Execution\TaskHandler;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\SubtitleChecks\BazarrSpeechSync;
use App\Tasks\User\Subtitles\SubtitleSyncTaskOption;
use App\Tasks\User\Subtitles\SyncSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Speech\SpeechCheckExamples;

/**
 * A subtitle from Bazarr is synced to the speech only while Sync Subtitles from Bazarr to the
 * Speech is on, only when its check found a change, and only when no person asked for the check.
 */
final class BazarrSpeechSyncTest extends TestCase
{
    /** @var list<array<array-key, mixed>> */
    private array $launched = [];

    public function testNothingIsSyncedWhileTheSettingIsOff(): void
    {
        self::assertSame([], $this->sync(false)->after([$this->row(1, SpeechCheckExamples::late(2000))], $this->listings()));
        self::assertSame([], $this->launched);
    }

    public function testASubtitleFromBazarrWhoseCheckFoundAChangeIsSyncedAgainstTheSpeech(): void
    {
        self::assertSame(['/m/a.en.srt'], $this->sync(true)->after([$this->row(1, SpeechCheckExamples::late(2000))], $this->listings()));
        self::assertCount(1, $this->launched);
        self::assertSame((new TaskRegistry())->keyFor(SyncSubtitleFiles::class), $this->launched[0]['task_key']);
        self::assertSame(['/m/a.en.srt'], $this->launched[0]['target_paths']);
        self::assertSame([SubtitleSyncTaskOption::METHOD => SubtitleSyncTaskOption::METHOD_SPEECH], $this->launched[0]['options']);
    }

    /**
     * Bazarr's hook said it finished writing the subtitle, and the sync follows from that hook a
     * moment later, so the sync says so too. Without it the file use check finds a file written
     * seconds ago and defers it, and nothing runs the sync again.
     */
    public function testTheSyncCarriesBazarrsWordThatItFinishedWritingTheSubtitle(): void
    {
        $this->sync(true)->after([$this->row(1, SpeechCheckExamples::late(2000))], $this->listings());

        self::assertTrue($this->launched[0]['writer_handover'] ?? false);
    }

    public function testASubtitleInSyncRefusedOrStillWaitingIsLeftAsItIs(): void
    {
        $rows = [
            $this->row(1, SpeechCheckExamples::lined([])),
            $this->row(1, SpeechCheckExamples::refused()),
            $this->row(1, SpeechCheckExamples::waiting()),
        ];

        self::assertSame([], $this->sync(true)->after($rows, $this->listings()));
    }

    public function testACheckAPersonAskedForIsLeftForThatPersonToSync(): void
    {
        self::assertSame([], $this->sync(true)->after([$this->row(1, SpeechCheckExamples::late(2000), byPerson: true)], $this->listings()));
    }

    public function testASubtitleFromAnotherSourceIsLeftAsItIs(): void
    {
        self::assertSame([], $this->sync(true)->after([$this->row(2, SpeechCheckExamples::late(2000))], $this->listings()));
    }

    /**
     * A row a person marked checked, or ignored, is theirs, so the sync never rewrites its
     * subtitle, which would put the row back on the page, as a check kept from before an update
     * and checked again after it would.
     */
    public function testASubtitleWhoseRowAPersonCheckedOrIgnoredIsLeftAsItIs(): void
    {
        $check = SpeechCheckExamples::late(2000);

        self::assertSame([], $this->sync(true)->after([$this->row(1, $check)], $this->listings(checkedAt: '2026-12-09 11:00:00')));
        self::assertSame([], $this->sync(true)->after([$this->row(1, $check)], $this->listings(ignoredAt: '2026-12-09 11:00:00')));
        self::assertSame([], $this->launched);
    }

    /**
     * A row listed again after its check was asked for holds a subtitle that changed since, such
     * as one Tabularr retimed, so the check is about the file as it was and the sync leaves it.
     */
    public function testASubtitleListedAgainAfterItsCheckWasAskedIsLeftAsItIs(): void
    {
        self::assertSame([], $this->sync(true)->after([$this->row(1, SpeechCheckExamples::late(2000))], $this->listings(listedAt: '2026-12-09 10:00:01')));
        self::assertSame([], $this->launched);
    }

    private function sync(bool $write): BazarrSpeechSync
    {
        $config = self::createStub(Config::class);
        $config->method('settingBool')->willReturnCallback(static fn(string $key): bool => $key === SpeechCheckSetting::BAZARR_WRITE && $write);
        $tasks = self::createStub(TaskHandler::class);
        $tasks->method('launch')->willReturnCallback(function (array $input): Result {
            $this->launched[] = $input;

            return Result::successWithArray(['job_id' => 9]);
        });

        return new BazarrSpeechSync($config, $tasks, new TaskRegistry(), new ResultHandler(self::createStub(LoggerInterface::class)), self::createStub(LoggerInterface::class));
    }

    private function row(int $listingId, SpeechCheck $check, bool $byPerson = false): SpeechCheckRow
    {
        $subject = new SpeechCheckSubject(7, '1:1', 'en', '/m/a.en.srt', '2:2', newSubtitleId: $listingId);

        return new SpeechCheckRow($subject->key(), $subject, null, $byPerson, '2026-12-09 10:00:00', $check);
    }

    /** @return array<int, NewSubtitleListing> Row 1 came from Bazarr and row 2 from a scan. */
    private function listings(string $listedAt = '2026-12-09 10:00:00', ?string $checkedAt = null, ?string $ignoredAt = null): array
    {
        $listing = static fn(int $id, NewSubtitleSource $source): NewSubtitleListing => new NewSubtitleListing(
            $id,
            40,
            null,
            'a.en.srt',
            '/m/a.en.srt',
            $source,
            NewSubtitleReason::New,
            $listedAt,
            $checkedAt,
            3,
            'Film',
            2012,
            'movie',
            null,
            null,
            ignoredAt: $ignoredAt,
        );

        return [1 => $listing(1, NewSubtitleSource::Bazarr), 2 => $listing(2, NewSubtitleSource::Scan)];
    }
}
