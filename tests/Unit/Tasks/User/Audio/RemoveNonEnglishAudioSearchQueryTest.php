<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Audio;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoGeneral;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoVideo;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\Tasks\Batch\Models\SearchMode;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Audio\RemoveNonEnglishAudio;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;
use Tests\Support\Tasks\LiveFileQueryFactory;
use Tests\Support\Tasks\SeedsAQueryPrefilterLibrary;

/**
 * The search query keeps every video whose audio the per-file check would remove, and leaves
 * out a video whose every audio track would go.
 */
final class RemoveNonEnglishAudioSearchQueryTest extends TestCase
{
    use SeedsAQueryPrefilterLibrary;

    /** Tags as scans and other writers store them, spellings the matcher reads alike included. */
    private const array TAGS = ['en', 'eng', 'EN', 'English', 'en-US', 'en_GB', "\ten", "\ten-US ",'ja', 'fr', 'und', 'UND', '', null, 'null', " und\t", 'zxx', 'mul', 'yue-HK', 'fil', 'xx'];

    /** The skips the query decides: nothing to remove, and nothing that would remain. */
    private const array DECIDED = ['Every audio track is in', 'The file has no audio tracks', 'No audio tracks would remain'];

    /** @var array{files: array<string, int>, unread: int, avi: int}|null the ids of what the first test of a process seeded */
    private static ?array $seeded = null;

    /** @var array<string, int> */
    private array $files = [];

    /** A video no scan has read, which a run on folders does not find until a scan reads it. */
    private int $unread = 0;

    /** An AVI with English and Japanese audio, which the check refuses for its container. */
    private int $avi = 0;

    protected function setUp(): void
    {
        // The 463 videos take over a second to write, and every test only reads them.
        $this->createPrefilterLibrary('two audio tracks', $this->seedVideos(...));
        self::$seeded ??= ['files' => $this->files, 'unread' => $this->unread, 'avi' => $this->avi];
        ['files' => $this->files, 'unread' => $this->unread, 'avi' => $this->avi] = self::$seeded;
    }

    private function seedVideos(): void
    {
        $languages = new LanguageUtils();
        foreach (self::TAGS as $first) {
            $this->files['one ' . var_export($first, true)] = $this->seedVideo([$first], $languages);
            foreach (self::TAGS as $second) {
                $this->files[var_export($first, true) . ' and ' . var_export($second, true)] = $this->seedVideo([$first, $second], $languages);
            }
        }
        $this->files['no audio'] = $this->seedPrefilterFile('No Audio.mkv', static fn(int $id): MediaInfoRecord => new MediaInfoRecord(
            general: new MediaInfoGeneral(mediaFileId: $id),
            videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'HEVC')],
        ));
        $this->unread = $this->seedPrefilterFile('No Record.mkv', null);
        $this->avi = $this->seedVideo(['en', 'ja'], $languages, 'avi');
    }

    protected function tearDown(): void
    {
        $this->closePrefilterLibrary();
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function options(): iterable
    {
        yield 'defaults' => [[]];
        yield 'undetermined removed' => [['remove_untagged' => true]];
        yield 'Japanese kept' => [['languages_to_keep' => ['ja']]];
        yield 'US English kept' => [['languages_to_keep' => ['en-US']]];
        yield 'English by name' => [['languages_to_keep' => ['English'], 'remove_untagged' => true]];
        yield 'Cantonese region' => [['languages_to_keep' => ['yue']]];
        yield 'undetermined kept and removed' => [['languages_to_keep' => ['und', 'zxx'], 'remove_untagged' => true]];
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
            self::DECIDED,
        );

        $seeded = array_map($this->prefilterFilePath(...), array_values($this->files));
        $selected = array_intersect($seeded, $this->prefilterSelection($task->getSearchQuery()));
        self::assertGreaterThan(0, $counts['acted']);
        self::assertCount($counts['acted'], $selected);
    }

    /** @return iterable<string, array{array<string, mixed>, string, bool}> */
    public static function selections(): iterable
    {
        yield 'only English' => [[], "one 'en'", false];
        yield 'English and British English' => [[], "'en' and 'en_GB'", false];
        yield 'several languages and no tag' => [[], "'mul' and NULL", false];
        yield 'English and Japanese' => [[], "'en' and 'ja'", true];
        yield 'English with a tab and Japanese' => [[], "'	en' and 'ja'", true];
        yield 'a blank tag and Japanese' => [[], "'' and 'ja'", true];
        yield 'undetermined and Japanese' => [[], "'und' and 'ja'", true];
        yield 'US English and Cantonese' => [[], "'en-US' and 'yue-HK'", true];
        yield 'only Japanese' => [[], "one 'ja'", false];
        yield 'Japanese and French' => [[], "'ja' and 'fr'", false];
        yield 'only zxx' => [[], "one 'zxx'", false];
        yield 'no audio' => [[], 'no audio', false];
        yield 'undetermined and Japanese, undetermined removed' => [['remove_untagged' => true], "'und' and 'ja'", false];
        yield 'a blank tag and English, undetermined removed' => [['remove_untagged' => true], "'' and 'en'", true];
        yield 'US English and British English, US English kept' => [['languages_to_keep' => ['en-US']], "'en-US' and 'en_GB'", true];
        yield 'US English with a tab and French, US English kept' => [['languages_to_keep' => ['en-US']], "'\ten-US ' and 'fr'", true];
        yield 'British English and English, US English kept' => [['languages_to_keep' => ['en-US']], "'en_GB' and 'en'", false];
    }

    /** @param array<string, mixed> $options */
    #[DataProvider('selections')]
    public function testTheQuerySelectsAVideoWithAKeptAndARemovedTrack(array $options, string $file, bool $selected): void
    {
        $paths = $this->prefilterSelection($this->task($options)->getSearchQuery());

        self::assertSame($selected, in_array($this->prefilterFilePath($this->files[$file]), $paths, true));
    }

    public function testTheQueryKeepsAnAviOnlyWhileOneOfItsTracksStays(): void
    {
        $path = $this->prefilterFilePath($this->avi);

        self::assertContains($path, $this->prefilterSelection($this->task([])->getSearchQuery()));
        self::assertNotContains($path, $this->prefilterSelection($this->task(['languages_to_keep' => ['fr']])->getSearchQuery()));
    }

    public function testTheQueryLeavesOutAnUnreadVideo(): void
    {
        $paths = $this->prefilterSelection($this->task([])->getSearchQuery());

        self::assertNotContains($this->prefilterFilePath($this->unread), $paths);
    }

    public function testAVideoNamedDirectlyStillSaysNoAudioWouldRemain(): void
    {
        $task = $this->task([]);
        $path = $this->prefilterFilePath($this->files["'ja' and 'fr'"]);

        $result = $task->processItem(new TaskRunFile($path));

        self::assertNotContains($path, $this->prefilterSelection($task->getSearchQuery()));
        self::assertStringContainsString('No audio tracks would remain', $result->getMessage());
    }

    public function testTheTaskFindsItsFilesWithItsQuery(): void
    {
        self::assertSame(SearchMode::QUERY, $this->task([])->getDefaultSearchMode());
    }

    /** @param list<?string> $tags */
    private function seedVideo(array $tags, LanguageUtils $languages, string $extension = 'mkv'): int
    {
        return $this->seedPrefilterFile('Video ' . count($this->files) . '.' . $extension, static function (int $id) use ($tags, $languages): MediaInfoRecord {
            $tracks = [];
            foreach ($tags as $order => $tag) {
                $tracks[] = new MediaInfoAudio(
                    mediaFileId: $id,
                    streamOrder: $order + 1,
                    format: 'AAC',
                    language: $tag,
                    languageNormalized: $languages->normalizeToIso2($tag),
                );
            }

            return new MediaInfoRecord(
                general: new MediaInfoGeneral(mediaFileId: $id),
                videoTracks: [new MediaInfoVideo(mediaFileId: $id, format: 'HEVC')],
                audioTracks: $tracks,
            );
        });
    }

    /** @param array<string, mixed> $options */
    private function task(array $options): RemoveNonEnglishAudio
    {
        $config = self::createStub(Config::class);
        $config->method('runOptions')->willReturn(RunOptionsFactory::with(['dry_run' => true]));
        $taskOptions = new TaskRunOptions();
        $taskOptions->initialize($options);
        $logger = self::createStub(LoggerInterface::class);

        return new RemoveNonEnglishAudio(
            $config,
            $logger,
            new ResultHandler($logger),
            $this->prefilterMediaInfoService(),
            $taskOptions,
            new LanguageUtils(),
            \Tests\Support\TrackRemovalWriterFactory::losingNothing(),
            new LanguageMatcher(new LanguageUtils()),
            LiveFileQueryFactory::create(),
            new \App\Tasks\Plans\TaskPlanRegistry(),
        );
    }
}
