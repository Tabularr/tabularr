<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Updates;

use App\Connections\Servarr\Clients\ServarrFilesClient;
use App\Connections\Servarr\Clients\ServarrRenamePreviewClient;
use App\Connections\Servarr\Models\ServarrApiFile;
use App\Connections\Servarr\Models\ServarrContext;
use App\Connections\Servarr\Models\ServarrTitleRef;
use App\Connections\Servarr\Models\ServarrTypeMeta;
use App\Connections\Servarr\Updates\ServarrFileRenameProcessor;
use App\Core\Models\LogLevel;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\StringUtils;
use App\MediaInfo\Database\MediaInfoRepository;
use App\MediaManager\Models\MediaManagerFileRename;
use App\MediaManager\Models\MediaManagerRenameAdjustments;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Drives plan() over real files in a temporary title folder, with Sonarr's preview and file
 * records stubbed at their clients and the app's track languages stubbed at the repository.
 * LanguageUtils is real, so the three-letter codes Sonarr sends meet the real normalizer.
 */
final class ServarrFileRenameProcessorTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private string $titlePath = '';

    /** @var array<int, array<string, mixed>>|null */
    private ?array $preview = [];

    /** @var array<int, ServarrApiFile> */
    private array $records = [];

    /** @var array<int, array<int, array<string, mixed>>> media file id to audio track rows */
    private array $audioRows = [];

    /** @var array<int, array<int, array<string, mixed>>> media file id to text track rows */
    private array $textRows = [];

    private bool $filesRead = false;

    protected function setUp(): void
    {
        $this->titlePath = $this->createTemporaryDirectory('rename-plan') . '/Show (2020) {tvdb-1}';
        mkdir($this->titlePath . '/Season 01', 0777, true);
    }

    public function testAPreviewThatCannotBeReadIsACommandFailure(): void
    {
        $this->preview = null;

        $result = $this->plan([$this->episode('E01 [EN+JA].mkv')]);

        self::assertTrue($result->isCommandFailure());
    }

    public function testASuggestedNameIsPlannedExactlyForBatchFilesOnly(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv');
        $this->preview = [
            self::suggestion(1329, 'Season 01/E01 [EN+JA].mkv', 'Season 01/E01 [JA].mkv'),
            self::suggestion(1330, 'Season 01/E02 [EN+JA].mkv', 'Season 01/E02 [JA].mkv'),
        ];

        $result = $this->plan([$file]);

        self::assertTrue($result->isSuccess());
        self::assertEquals(
            [$file->getRealPath() => MediaManagerFileRename::rename(1329, $file->getRealPath(), $this->titlePath . '/Season 01/E01 [JA].mkv')],
            $result->getValue(),
        );
        self::assertFalse($this->filesRead);
    }

    public function testTheSuggestionIsWrittenAsItIsWhenNoAdjustmentIsOn(): void
    {
        $file = $this->episode('E01.mkv');
        $this->preview = [self::suggestion(1, 'Season 01/E01.mkv', 'Season 01/Show (2020) (2020) - E01.mkv')];

        $plan = $this->plan([$file])->getValue();

        self::assertSame($this->titlePath . '/Season 01/Show (2020) (2020) - E01.mkv', ($plan[$file->getRealPath()] ?? null)?->newPath);
    }

    public function testRemoveRepeatedYearAdjustsTheWrittenName(): void
    {
        $file = $this->episode('E01.mkv');
        $this->preview = [self::suggestion(1, 'Season 01/E01.mkv', 'Season 01/Show (2020) (2020) - E01.mkv')];

        $plan = $this->plan([$file], new MediaManagerRenameAdjustments(removeRepeatedYear: true))->getValue();

        self::assertSame($this->titlePath . '/Season 01/Show (2020) - E01.mkv', ($plan[$file->getRealPath()] ?? null)?->newPath);
    }

    public function testStripSpecialCharactersAdjustsTheWrittenName(): void
    {
        $file = $this->episode('E01.mkv');
        $this->preview = [self::suggestion(1, 'Season 01/E01.mkv', 'Season 01/E01: Pilot.mkv')];

        $plan = $this->plan([$file], new MediaManagerRenameAdjustments(stripSpecialCharacters: true))->getValue();

        self::assertSame($this->titlePath . '/Season 01/E01 Pilot.mkv', ($plan[$file->getRealPath()] ?? null)?->newPath);
    }

    public function testAnAdjustmentThatGivesBackTheCurrentNameLeavesTheFileOut(): void
    {
        $file = $this->episode('Show (2020) - E01.mkv');
        $this->preview = [self::suggestion(1, 'Season 01/Show (2020) - E01.mkv', 'Season 01/Show (2020) (2020) - E01.mkv')];

        self::assertSame([], $this->plan([$file], new MediaManagerRenameAdjustments(removeRepeatedYear: true))->getValue());
    }

    public function testASizeSonarrHasNotReadSkipsTheWholeTitleWithAWarning(): void
    {
        $file = $this->episode('E01 [EN+JA].mkv', 'twelve bytes');
        $this->records = [self::record(1329, 'Season 01/E01 [EN+JA].mkv', 99, 'eng/jpn')];
        $this->preview = [self::suggestion(1329, 'Season 01/E01 [EN+JA].mkv', 'Season 01/E01 [JA].mkv')];

        $result = $this->plan([$file], verifyCurrent: true);

        self::assertTrue($result->isFailure());
        self::assertSame(LogLevel::Warning, $result->getLogLevel());
        self::assertStringContainsString('Sonarr has not read "E01 [EN+JA].mkv" since it changed: it stores 99 bytes and the file has 12', $result->getMessage());
    }

    public function testStaleAudioLanguagesSkipTheFileEvenWithNoSuggestion(): void
    {
        $file = $this->episode('E04 [EN+JA].mkv', 'twelve bytes', 41);
        $this->records = [self::record(1331, 'Season 01/E04 [EN+JA].mkv', 12, 'eng/jpn')];
        $this->audioRows = [41 => [['language' => 'es', 'language_normalized' => 'ES'], ['language' => 'ja', 'language_normalized' => 'JA']]];

        $plan = $this->plan([$file], verifyCurrent: true)->getValue();

        $skip = $plan[$file->getRealPath()] ?? null;
        self::assertNotNull($skip);
        self::assertSame(1331, $skip->fileId);
        self::assertSame(
            'Sonarr still lists audio languages EN+JA, and the file has ES+JA. An edit that keeps the file size is not re-read by a rescan, so its suggested name is out of date.',
            $skip->skipReason,
        );
    }

    public function testStaleSubtitleLanguagesSkipTheFile(): void
    {
        $file = $this->episode('E01.mkv', 'twelve bytes', 41);
        $this->records = [self::record(1, 'Season 01/E01.mkv', 12, 'jpn', 'eng/eng')];
        $this->audioRows = [41 => [['language' => 'ja', 'language_normalized' => 'JA']]];
        $this->textRows = [41 => [['language' => 'es', 'language_normalized' => 'ES']]];

        $skip = $this->plan([$file], verifyCurrent: true)->getValue()[$file->getRealPath()] ?? null;

        self::assertNotNull($skip);
        self::assertStringContainsString('subtitle languages EN, and the file has ES', (string) $skip->skipReason);
    }

    public function testMatchingLanguagesInAnyOrderAndCaseKeepTheSuggestion(): void
    {
        $file = $this->episode('E02 [EN+JA].mkv', 'twelve bytes', 41);
        $this->records = [self::record(1329, 'Season 01/E02 [EN+JA].mkv', 12, 'jpn/eng/und', 'eng')];
        $this->audioRows = [41 => [['language' => 'en', 'language_normalized' => 'EN'], ['language' => 'ja', 'language_normalized' => null], ['language' => null, 'language_normalized' => null]]];
        $this->textRows = [41 => [['language' => 'en-US', 'language_normalized' => 'EN']]];
        $this->preview = [self::suggestion(1329, 'Season 01/E02 [EN+JA].mkv', 'Season 01/E02 [JA].mkv')];

        $rename = $this->plan([$file], verifyCurrent: true)->getValue()[$file->getRealPath()] ?? null;

        self::assertNull($rename?->skipReason);
        self::assertSame($this->titlePath . '/Season 01/E02 [JA].mkv', $rename?->newPath);
    }

    public function testAFileTheAppHasNoTracksForIsNotLanguageChecked(): void
    {
        $file = $this->episode('E02.mkv', 'twelve bytes', 41);
        $this->records = [self::record(1, 'Season 01/E02.mkv', 12, 'eng/jpn')];
        $this->preview = [self::suggestion(1, 'Season 01/E02.mkv', 'Season 01/E02 [EN+JA].mkv')];

        $rename = $this->plan([$file], verifyCurrent: true)->getValue()[$file->getRealPath()] ?? null;

        self::assertNull($rename?->skipReason);
    }

    // helpers

    private function episode(string $name, string $contents = 'video', ?int $mediaFileId = null): TaskRunFile
    {
        $path = $this->titlePath . '/Season 01/' . $name;
        file_put_contents($path, $contents);
        $file = new TaskRunFile($path);
        if ($mediaFileId !== null) {
            $file->setDbIdentityResolver(static fn(): array => ['media_file_id' => $mediaFileId]);
        }

        return $file;
    }

    /** @return array<string, mixed> */
    private static function suggestion(int $fileId, string $existing, string $new): array
    {
        return ['seriesId' => 34, 'episodeFileId' => $fileId, 'existingPath' => $existing, 'newPath' => $new];
    }

    private static function record(int $id, string $relativePath, int $size, string $audio, string $subtitles = ''): ServarrApiFile
    {
        return ServarrApiFile::fromApiData([
            'id'           => $id,
            'seriesId'     => 34,
            'relativePath' => $relativePath,
            'path'         => '/media/Show/' . $relativePath,
            'size'         => $size,
            'mediaInfo'    => ['audioLanguages' => $audio, 'subtitles' => $subtitles],
        ], 'seriesId');
    }

    /**
     * @param list<TaskRunFile> $files
     * @return \App\Core\Models\Result<array<string, MediaManagerFileRename>>
     */
    private function plan(array $files, ?MediaManagerRenameAdjustments $adjustments = null, bool $verifyCurrent = false, bool $managerOnWindows = false): \App\Core\Models\Result
    {
        $meta = ServarrTypeMeta::forType('sonarr');
        self::assertNotNull($meta);
        $mappings = $managerOnWindows ? [['remote' => 'D:\\TV', 'local' => dirname($this->titlePath)]] : [];
        $context = new ServarrContext($meta, $this->titlePath, 'http://host', 'key', 1, 'Sonarr', $mappings);

        $previews = self::createStub(ServarrRenamePreviewClient::class);
        $previews->method('getPreview')->willReturn($this->preview);
        $filesClient = self::createStub(ServarrFilesClient::class);
        $filesClient->method('getFiles')->willReturnCallback(function (): array {
            $this->filesRead = true;
            return $this->records;
        });
        $mediaInfo = self::createStub(MediaInfoRepository::class);
        $mediaInfo->method('findAudioTrackRowsByMediaFileId')->willReturnCallback(fn(int $id): array => $this->audioRows[$id] ?? []);
        $mediaInfo->method('findTextTrackRowsByMediaFileId')->willReturnCallback(fn(int $id): array => $this->textRows[$id] ?? []);

        $sut = new ServarrFileRenameProcessor(
            new SpyLogger(),
            $this->stringUtils(),
            $previews,
            $filesClient,
            $mediaInfo,
            new LanguageUtils(),
        );

        return $sut->plan(new ServarrTitleRef($context, 34), $files, $adjustments ?? new MediaManagerRenameAdjustments(), $verifyCurrent);
    }

    /** Removes a colon, which is enough to tell an applied strip from a skipped one. */
    private function stringUtils(): StringUtils&Stub
    {
        $stringUtils = self::createStub(StringUtils::class);
        $stringUtils->method('stripSpecialCharacters')->willReturnCallback(
            static fn(string $str): string => str_replace(':', '', $str),
        );

        return $stringUtils;
    }

    /** A missing suggestion does not hide a later rename in the same batch. */
    public function testUnplannedFirstFileDoesNotStopLaterSuggestions(): void
    {
        $first = $this->episode('E01.mkv');
        $second = $this->episode('E02.mkv');
        $this->preview = [self::suggestion(2, 'Season 01/E02.mkv', 'Season 01/New E02.mkv')];
        $result = $this->plan([$first, $second]);
        self::assertTrue($result->isSuccess());
        self::assertSame([$second->getRealPath()], array_keys($result->getValue()));
        self::assertSame($this->titlePath . '/Season 01/New E02.mkv', $result->getValue()[$second->getRealPath()]->newPath);
    }

    /** An unchanged adjusted name does not hide the next file's rename. */
    public function testUnchangedFirstSuggestionDoesNotStopLaterRenames(): void
    {
        $first = $this->episode('Show (2020) - E01.mkv');
        $second = $this->episode('E02.mkv');
        $this->preview = [
            self::suggestion(1, 'Season 01/Show (2020) - E01.mkv', 'Season 01/Show (2020) (2020) - E01.mkv'),
            self::suggestion(2, 'Season 01/E02.mkv', 'Season 01/New E02.mkv'),
        ];
        $result = $this->plan([$first, $second], new MediaManagerRenameAdjustments(removeRepeatedYear: true));
        self::assertTrue($result->isSuccess());
        self::assertSame([$second->getRealPath()], array_keys($result->getValue()));
    }

    /** A file with matching size does not hide a later stale file. */
    public function testSizeVerificationChecksTheWholeBatch(): void
    {
        $first = $this->episode('E01.mkv');
        $second = $this->episode('E02.mkv');
        $this->records = [self::record(1, 'Season 01/E01.mkv', 5, ''), self::record(2, 'Season 01/E02.mkv', 99, '')];
        self::assertTrue($this->plan([$first, $second], verifyCurrent: true)->isFailure());
    }

    /** Subtitle tracks are checked when the audio track list is empty. */
    public function testEmptyAudioTracksDoNotSuppressSubtitleVerification(): void
    {
        $file = $this->episode('E01.mkv', 'video', 41);
        $this->records = [self::record(1, 'Season 01/E01.mkv', 5, '', 'eng')];
        $this->textRows = [41 => [['language' => 'es', 'language_normalized' => 'ES']]];
        $result = $this->plan([$file], verifyCurrent: true);
        self::assertTrue($result->isSuccess());
        self::assertNotNull($result->getValue()[$file->getRealPath()]->skipReason);
    }

    /** A suggestion that names a path outside the title folder is skipped, never planned as a move. */
    public function testASuggestionThatLeavesTheTitleFolderIsSkipped(): void
    {
        $climb = $this->episode('E01.mkv');
        $backslashes = $this->episode('E02.mkv');
        $absolute = $this->episode('E03.mkv');
        $this->preview = [
            self::suggestion(1, 'Season 01/E01.mkv', '../../../outside/E01.mkv'),
            self::suggestion(2, 'Season 01/E02.mkv', '..\\..\\outside\\E02.mkv'),
            self::suggestion(3, 'Season 01/E03.mkv', '/outside/E03.mkv'),
        ];

        foreach ([new MediaManagerRenameAdjustments(), new MediaManagerRenameAdjustments(removeRepeatedYear: true)] as $adjustments) {
            $plan = $this->plan([$climb, $backslashes, $absolute], $adjustments, managerOnWindows: true)->getValue();
            foreach ([$climb, $backslashes, $absolute] as $file) {
                $rename = $plan[$file->getRealPath()] ?? null;
                self::assertNotNull($rename);
                self::assertTrue($rename->leavesTitleFolder);
                self::assertSame($file->getRealPath(), $rename->newPath);
                self::assertStringContainsString('not a path inside the title folder', (string) $rename->skipReason);
            }
        }
    }

    /** A suggestion in backslashes from a media manager on Windows names the same folders. */
    public function testASuggestionInBackslashesIsJoinedWithForwardSlashes(): void
    {
        $file = $this->episode('E01.mkv');
        $this->preview = [self::suggestion(1, 'Season 01\\E01.mkv', 'Season 01\\Show - E01.mkv')];

        $plan = $this->plan([$file], managerOnWindows: true)->getValue();

        self::assertSame($this->titlePath . '/Season 01/Show - E01.mkv', ($plan[$file->getRealPath()] ?? null)?->newPath);
    }

    /** The stored size of a file in backslashes is compared too, so a title that was not rescanned is skipped. */
    public function testAStaleSizeIsFoundForAFileListedInBackslashes(): void
    {
        $file = $this->episode('E01.mkv');
        $this->records = [self::record(1, 'Season 01\\E01.mkv', 99, '')];

        self::assertTrue($this->plan([$file], verifyCurrent: true)->isFailure());
    }
}
