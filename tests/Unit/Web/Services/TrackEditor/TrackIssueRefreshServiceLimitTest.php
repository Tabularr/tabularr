<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Config\SettingsRegistry;
use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaFileRepository;
use App\Library\Models\MediaFile;
use App\MediaInfo\Database\MediaInfoRepository;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Web\Services\TrackEditor\TrackIssueRefreshService;
use PHPUnit\Framework\TestCase;
use Tests\Support\TrackIssueTestFactory;

/**
 * The track checks take as many files as the Edit Tracks dialog opens, because a check the
 * dialog cannot run leaves a person editing files it says nothing about.
 */
final class TrackIssueRefreshServiceLimitTest extends TestCase
{
    public function testTheChecksTakeEveryFileTheDialogOpens(): void
    {
        $result = $this->service()->evaluate(self::plan(SettingsRegistry::TRACK_EDITOR_DIALOG_MAX_FILES));

        self::assertTrue($result->isSuccess(), $result->getMessage());
    }

    public function testTheChecksRefuseOneFileMoreThanTheDialogOpens(): void
    {
        $result = $this->service()->evaluate(self::plan(SettingsRegistry::TRACK_EDITOR_DIALOG_MAX_FILES + 1));

        self::assertTrue($result->isInvalidArgumentFailure());
        self::assertSame('The track checks take at most 2,000 files at once.', $result->getMessage());
    }

    private function service(): TrackIssueRefreshService
    {
        // No file is in the library, so each check stops at its first file and reads nothing more.
        $files = self::createStub(MediaFileRepository::class);
        $files->method('findFileById')->willReturn(Result::successWithNullableObject(null, MediaFile::class));

        return new TrackIssueRefreshService(
            $files,
            self::createStub(MediaInfoRepository::class),
            new TrackSnapshotService(new TrackLanguageNormalizer(new LanguageUtils())),
            TrackIssueTestFactory::checks(),
            self::createStub(ResultHandler::class),
        );
    }

    /** @return array<string, mixed> */
    private static function plan(int $files): array
    {
        $entries = [];
        for ($id = 1; $id <= $files; $id++) {
            $entries[] = ['media_file_id' => $id, 'path' => '/media/Show/episode ' . $id . '.mkv', 'container' => 'mkv', 'tracks' => [
                ['source_stream_order' => 0, 'uid' => 'video-' . $id, 'stream_kind' => 'video', 'title_edit' => ['operation' => 'leave'], 'flags' => []],
            ]];
        }

        return ['version' => 2, 'entries' => $entries];
    }
}
