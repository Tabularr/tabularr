<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Config\Config;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\LiveFileFinder;
use App\Library\Files\MediaFileEventRepository;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\MediaInfoParseSpeed;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Services\MediaInfoService;
use App\MediaInfo\Services\SilentShareBudget;
use App\MediaTable\Presets\UiPresetRepository;
use App\Tasks\Execution\TaskPresetRepository;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Web\Services\FileIconService;
use App\Web\Services\Files\CurrentFile;
use App\Web\Services\TrackEditor\TrackDetailedReads;
use App\Web\Services\TrackEditor\TrackEditorPresenter;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;
use Tests\Support\Clock\SettableMonotonicClock;
use Tests\Support\Files\FileLookup;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\TrackIssueTestFactory;

/** The Edit Tracks button reads the files that wait in detail and gives their tracks as they are then. */
final class TrackDetailedReadsTest extends TestCase
{
    /** @var list<int> The files the reads were asked for, in order. */
    private array $read = [];

    private SettableMonotonicClock $clock;

    private bool $stopsAtTheEnd = false;

    public function testTheFilesAreReadAtOnceAndGiveTheirTracks(): void
    {
        $read = $this->reads()->read([1, 3, 1]);

        self::assertTrue($read->isSuccess(), $read->getMessage());
        self::assertSame([1, 3], $this->read);
        $views = $read->getValue();
        self::assertSame([[1, false], [3, false]], array_map(static fn(array $view): array => [$view['mediaFileId'], $view['fastRead']], $views));
        self::assertSame(['mediaFileId', 'fastRead', 'tracks'], array_keys($views[0]));
        self::assertSame('DTS', $views[0]['tracks'][0]['codec_raw']);
    }

    /** A request reads no more than the dialog sends at a time, and starts no read once it has run for half a minute. */
    public function testARequestIsBounded(): void
    {
        $this->reads()->read(range(1, 20))->log(new ResultHandler(new SpyLogger()), __METHOD__);

        self::assertCount(TrackDetailedReads::FILES_AT_A_TIME, $this->read);
        self::assertTrue($this->stopsAtTheEnd);
    }

    private function reads(): TrackDetailedReads
    {
        $this->clock = new SettableMonotonicClock();
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturnCallback(FileLookup::answering(static fn(int $id): MediaFile => new MediaFile($id, 10, 1, '/m/' . $id . '.mkv', $id . '.mkv', 'mkv', 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')));
        $service = self::createStub(MediaInfoService::class);
        $service->method('readDetailedFiles')->willReturnCallback(function (\Closure $nextFiles, int $total, SilentShareBudget $shares, \Closure $onRead, \Closure $stopRequested): Result {
            self::assertFalse($stopRequested());
            /** @var \Closure(): array<int, string> $nextFiles */
            while (($files = $nextFiles()) !== []) {
                self::assertCount($total, $files);
                foreach ($files as $id => $path) {
                    $this->read[] = $id;
                    $onRead($id, $path, Result::successWithBool(true));
                }
            }
            $this->clock->advance(30);
            $this->stopsAtTheEnd = $stopRequested();

            return Result::success();
        });
        $logger = new SpyLogger();
        $results = new ResultHandler($logger);
        $mediainfo = self::createStub(MediaInfoRepository::class);
        $mediainfo->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: 1, format: 'Matroska', parseSpeed: MediaInfoParseSpeed::Standard),
            audioTracks: [new MediaInfoAudio(streamOrder: 1, uniqueId: 'audio-1', format: 'DTS', formatCommercialIfAny: 'DTS-HD Master Audio')],
        )));
        $languages = new LanguageUtils();
        $presenter = new TrackEditorPresenter($files, $mediainfo, self::createStub(TaskPresetRepository::class), new TrackSnapshotService(new TrackLanguageNormalizer($languages)), $languages, $results, self::createStub(UiPresetRepository::class), self::createStub(Config::class), new FileIconService(), new LanguageCatalog($languages), TrackIssueTestFactory::checks(), new TaskRegistry());
        $current = new CurrentFile(new LiveFileFinder($files, self::createStub(MediaFileEventRepository::class), $logger), $files, $results);

        return new TrackDetailedReads($files, $service, $presenter, $current, $this->clock, $results, $logger);
    }
}
