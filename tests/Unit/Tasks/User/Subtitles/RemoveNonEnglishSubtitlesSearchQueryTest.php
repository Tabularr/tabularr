<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\TrackRemovalWriter;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\RemoveNonEnglishSubtitles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/** The search query keeps every video whose subtitles the per-file check would remove. */
final class RemoveNonEnglishSubtitlesSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    /** Tags as scans and other writers store them, spellings the matcher reads alike included. */
    private const array TAGS = ['en', 'eng', 'English', 'en-US', 'en_GB', 'ja', 'fr', 'und', '', null, 'NULL', " und\t", 'mul', 'yue-HK', 'xx'];

    /** @var array<string, int> */
    private array $files = [];

    protected function setUp(): void
    {
        $this->createPrefilterLibrary();
        $languages = new LanguageUtils();
        foreach (self::TAGS as $first) {
            foreach ([null, false, true] as $forced) {
                $this->files['one ' . var_export($first, true) . ' forced ' . var_export($forced, true)] = $this->seedVideo([[$first, $forced]], $languages);
            }
            foreach (self::TAGS as $second) {
                $this->files[var_export($first, true) . ' forced and ' . var_export($second, true)] = $this->seedVideo([[$first, true], [$second, false]], $languages);
            }
        }
        $this->files['no subtitles'] = $this->seedPrefilterFile('No Subtitles.mkv', static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id),
        ));
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function options(): iterable
    {
        yield 'defaults' => [[]];
        yield 'forced kept' => [['keep_forced' => true]];
        yield 'undetermined removed' => [['remove_untagged' => true]];
        yield 'forced kept and undetermined removed' => [['keep_forced' => true, 'remove_untagged' => true]];
        yield 'Japanese kept' => [['languages_to_keep' => ['ja'], 'keep_forced' => true]];
        yield 'US English kept' => [['languages_to_keep' => ['en-US'], 'remove_untagged' => true]];
        yield 'Cantonese region' => [['languages_to_keep' => ['yue']]];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('options')]
    public function testTheQueryKeepsEveryVideoTheCheckActsOn(array $options): void
    {
        $task = $this->task($options);

        $counts = $this->assertQueryKeepsEveryActedOnFile(
            $task->getSearchQuery(),
            $this->files,
            static fn(string $path) => $task->processItem(new TaskRunFile($path)),
            ['Every subtitle track is in', 'The file has no subtitle tracks'],
        );

        self::assertGreaterThan(0, $counts['acted']);
        self::assertLessThan(count($this->files), $counts['selected']);
    }

    public function testKeepForcedLeavesOutAVideoWhoseOnlyForeignTrackIsForced(): void
    {
        $file = $this->prefilterFilePath($this->files["one 'ja' forced true"]);

        self::assertSame([true, false], [
            in_array($file, $this->prefilterSelection($this->task([])->getSearchQuery()), true),
            in_array($file, $this->prefilterSelection($this->task(['keep_forced' => true])->getSearchQuery()), true),
        ]);
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task([])->getDefaultSearchMode());
    }

    /** @param list<array{0: ?string, 1: ?bool}> $tracks */
    private function seedVideo(array $tracks, LanguageUtils $languages): int
    {
        return $this->seedPrefilterFile('Video ' . count($this->files) . '.mkv', static function (int $id) use ($tracks, $languages): MediaInfoRecord {
            $text = [];
            foreach ($tracks as $order => [$tag, $forced]) {
                $text[] = new MediaInfoText(
                    mediaFileId: $id,
                    streamOrder: $order + 2,
                    format: 'UTF-8',
                    language: $tag,
                    languageNormalized: $languages->normalizeToIso2($tag),
                    forced: $forced,
                );
            }

            return new MediaInfoRecord(general: new MediaInfoGeneral(mediaFileId: $id), textTracks: $text);
        });
    }

    /** @param array<string, mixed> $options */
    private function task(array $options): RemoveNonEnglishSubtitles
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $logger = self::createStub(LoggerInterface::class);
        $installer = self::createStub(FileInstaller::class);
        $installer->method('planNewVersionPath')->willReturn(Result::success());

        return new RemoveNonEnglishSubtitles(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->prefilterMediaInfoService(),
            $installer,
            $taskOptions,
            new LanguageUtils(),
            self::createStub(TrackRemovalWriter::class),
            new LanguageMatcher(new LanguageUtils()),
            LiveFileQueryFactory::create(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
        );
    }
}
