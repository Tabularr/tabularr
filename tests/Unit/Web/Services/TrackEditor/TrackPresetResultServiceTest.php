<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Web\Services\TrackEditor\TrackPresetResultPresenter;
use App\Web\Services\TrackEditor\TrackPresetResultService;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Files\FileLookup;
use Tests\Support\Files\UnreadableMediaFiles;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * The result panel's compile of an unsaved recipe on one file, and the reasons it shows
 * instead when it cannot.
 */
final class TrackPresetResultServiceTest extends TestCase
{
    use UnreadableMediaFiles;
    use CreatesTemporaryDirectories;
    /** @var Stub&MediaFileRepository */
    private MediaFileRepository $mediaFileRepository;
    /** @var Stub&MediaInfoRepository */
    private MediaInfoRepository $mediainfoRepository;

    protected function setUp(): void
    {
        $this->mediaFileRepository = self::createStub(MediaFileRepository::class);
        $this->mediainfoRepository = self::createStub(MediaInfoRepository::class);
    }

    public function testCompilesTheRecipeOnTheFile(): void
    {
        $this->file('D:/media/a.mkv');
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', title: 'Stereo', language: 'en', channels: 2),
            new MediaInfoAudio(streamOrder: 1, streamKindOrder: 1, uniqueId: 'b', format: 'AC-3', title: 'Surround', language: 'en', channels: 6),
        ])));

        $result = $this->service()->result(['version' => 2, 'audio' => ['order' => ['mode' => 'sort', 'rules' => [['by' => 'channels', 'direction' => 'descending']]]]], 5);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['Surround', 'Stereo'], array_column($result->getValue()['groups'][0]['after'], 'name'));
    }

    /**
     * `{language_name}` writes a regional tag's name with its region, as the Edit Tracks picker
     * and a track's Language field name it, so a pt-BR track and a pt-PT track are told apart,
     * in the titles and in the example under the template.
     */
    public function testTheLanguageNameTokenNamesARegionalTagWithItsRegion(): void
    {
        $this->file('D:/media/a.mkv');
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::successWithObject(new MediaInfoRecord(audioTracks: [
            new MediaInfoAudio(streamOrder: 0, streamKindOrder: 0, uniqueId: 'a', format: 'AAC', title: 'One', language: 'pt-BR', channels: 2),
            new MediaInfoAudio(streamOrder: 1, streamKindOrder: 1, uniqueId: 'b', format: 'AAC', title: 'Two', language: 'pt-PT', channels: 2),
            new MediaInfoAudio(streamOrder: 2, streamKindOrder: 2, uniqueId: 'c', format: 'AAC', title: 'Three', language: 'en-US', channels: 2),
            new MediaInfoAudio(streamOrder: 3, streamKindOrder: 3, uniqueId: 'd', format: 'AAC', title: 'Four', language: 'en', channels: 2),
        ])));

        $result = $this->service()->result(['version' => 2, 'audio' => ['names' => ['mode' => 'template', 'template' => '{language_name}']]], 5);

        self::assertTrue($result->isSuccess(), $result->getMessage());
        self::assertSame(['Portuguese (Brazil)', 'Portuguese (Portugal)', 'English (United States)', 'English'], array_column($result->getValue()['groups'][0]['after'], 'name'));
        self::assertSame('Portuguese (Brazil)', $result->getValue()['example']['audio']['language_name'] ?? null);
    }

    /** A template typed halfway is a state the form passes through, so it does not reach the Events page. */
    public function testARecipeTheParserRefusesIsADebugFailure(): void
    {
        $result = $this->service()->result(['version' => 2, 'audio' => ['names' => ['mode' => 'template', 'template' => '{language_nam}']]], 5);

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame(LogLevel::Debug, $result->getLogLevel());
        self::assertStringStartsWith('This preset cannot run yet. Track Names under Audio ', $result->getMessage());
    }

    /** A file the database did not answer about is the database's failure, not a file no longer in the library. */
    public function testAFileReadThatFailsIsTheDatabasesFailure(): void
    {
        $unreadable = $this->unreadableMediaFiles($this->createTemporaryDirectory('unreadable'));
        $this->mediaFileRepository->method('findFileById')->willReturnCallback(static fn(int $id): mixed => $unreadable->findFileById($id));

        self::assertTrue($this->service()->result(['version' => 2], 5)->isDatabaseFailure());
    }

    public function testAFileNoLongerInTheLibraryIsReported(): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(FileLookup::found(null));
        $result = $this->service()->result(['version' => 2], 5);

        self::assertTrue($result->isFileNotFoundFailure());
        self::assertSame('This file is no longer in the library.', $result->getMessage());
        self::assertSame(LogLevel::Info, $result->getLogLevel());
    }

    public function testAContainerEditTracksDoesNotChangeIsReported(): void
    {
        $this->file('D:/media/a.flac');

        self::assertSame(NameMark::fromStars('*Edit Tracks* changes MKV, MP4, M4V, and MOV files only.'), $this->service()->result(['version' => 2], 5)->getMessage());
    }

    public function testAFileWithNoMediaInfoIsReported(): void
    {
        $this->file('D:/media/a.mkv');
        $this->mediainfoRepository->method('findRecordByMediaFileId')->willReturn(Result::success());

        self::assertSame('This file has no track information yet. Scan it first.', $this->service()->result(['version' => 2], 5)->getMessage());
    }

    private function file(string $path): void
    {
        $this->mediaFileRepository->method('findFileById')->willReturn(
            FileLookup::found(new MediaFile(5, 10, 1, $path, basename($path), pathinfo($path, PATHINFO_EXTENSION), 1, null, 1, null, null, '2026-01-01 00:00:00', 'en')),
        );
    }

    private function service(): TrackPresetResultService
    {
        $resultHandler = self::createStub(ResultHandler::class);
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());

        return new TrackPresetResultService(
            $this->mediaFileRepository,
            $this->mediainfoRepository,
            new TrackSnapshotService($normalizer),
            new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser()),
            new TrackRecipeV2Compiler(
                $normalizer,
                new TrackRoleDetector(),
                new TrackConditionEvaluator($normalizer),
                new TrackKeepSelector(),
                new TrackSortRuleSorter(),
                new TrackSafetyValidator(),
                new TrackTitleTransformer(),
            ),
            new TrackPresetResultPresenter($normalizer, new TrackRoleDetector(), new TrackTitleTransformer(), \Tests\Support\TrackIssueTestFactory::evaluator()),
            new LanguageUtils(),
            $resultHandler,
        );
    }
}
