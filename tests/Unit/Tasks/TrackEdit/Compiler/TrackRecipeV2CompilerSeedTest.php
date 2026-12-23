<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit\Compiler;

use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use App\MediaInfo\Models\MediaInfoAudio;
use App\MediaInfo\Models\MediaInfoRecord;
use App\MediaInfo\Models\MediaInfoText;
use App\MediaInfo\Models\MediaInfoVideo;
use App\Tasks\TrackEdit\Compiler\TrackCompilationPreview;
use App\Tasks\TrackEdit\Compiler\TrackConditionEvaluator;
use App\Tasks\TrackEdit\Compiler\TrackKeepSelector;
use App\Tasks\TrackEdit\Compiler\TrackRecipeV2Compiler;
use App\Tasks\TrackEdit\Compiler\TrackSafetyValidator;
use App\Tasks\TrackEdit\Compiler\TrackSortRuleSorter;
use App\Tasks\TrackEdit\Compiler\TrackTitleTransformer;
use App\Tasks\TrackEdit\Recipe\V2\TrackCustomRuleParser;
use App\Tasks\TrackEdit\Recipe\V2\TrackRecipeV2Parser;
use App\Tasks\TrackEdit\TrackFileSnapshot;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;
use App\Tasks\TrackEdit\TrackSnapshotService;
use App\Web\Services\StarterPresetSeeder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The track presets a new install starts with give the expected tracks on three real files from
 * a library copy.
 */
final class TrackRecipeV2CompilerSeedTest extends TestCase
{
    /** @return iterable<string, array{string, string, list<string>}> */
    public static function presetsAndFiles(): iterable
    {
        foreach (self::expected() as $preset => $byFile) {
            foreach ($byFile as $file => $tracks) {
                yield $preset . ' on ' . $file => [$preset, $file, $tracks];
            }
        }
    }

    /** @param list<string> $expected */
    #[DataProvider('presetsAndFiles')]
    public function testTheSeedGivesTheExpectedTracks(string $preset, string $file, array $expected): void
    {
        $seeds = self::seeds();
        self::assertArrayHasKey($preset, $seeds);

        self::assertSame($expected, $this->summary($this->compileV2($this->snapshot(self::files()[$file]), $seeds[$preset])));
    }

    public function testEverySeedIsCovered(): void
    {
        self::assertSame(array_keys(self::expected()), array_keys(self::seeds()));
    }

    /** The expectations are not vacuous: these presets change these files. */
    public function testThePresetsChangeTheseFiles(): void
    {
        $changed = [];
        foreach (self::files() as $name => $rows) {
            $snapshot = $this->snapshot($rows);
            $source = $this->summary($this->compileV2($snapshot, ['version' => 2]));
            foreach (self::seeds() as $preset => $recipe) {
                if ($this->summary($this->compileV2($snapshot, $recipe)) !== $source) {
                    $changed[] = $preset . ' on ' . $name;
                }
            }
        }

        self::assertSame([
            'English First on Misanthrope S01E02',
            'Anime Dual Audio on Armitage III S00E02',
            'English First on Armitage III S00E02',
            'Original Language First on Armitage III S00E02',
            'Anime Dual Audio on Better Call Saul S03E03',
            'English First on Better Call Saul S03E03',
        ], $changed);
    }

    /**
     * Each seed's kept tracks per file, as `stream order|language|title|default|forced`.
     *
     * @return array<string, array<string, list<string>>>
     */
    private static function expected(): array
    {
        return [
            'Anime Dual Audio' => [
                'Misanthrope S01E02' => ['0|und||true|false', '1|ja||true|false', '2|en||false|false', '3|en|Forced (Signs only)|false|true', '4|en||true|false', '5|en|Dubtitle (SDH)|false|false'],
                'Armitage III S00E02' => ['0|und||true|false', '3|ja||true|false', '4|ja||false|false', '1|en||false|false', '2|en||false|false', '5|en||true|false'],
                'Better Call Saul S03E03' => ['0|und||true|false', '1|en|DTS-HD MA 5.1|true|false', '2|en|Commentary by Creator Peter Gould, Writer Gennifer Hutchison|false|false', '3|en|English (Forced)|false|true', '4|en|English|true|false', '5|en|English (SDH)|false|false', '6|en|English (Commentary)|false|false'],
            ],
            'English First' => [
                'Misanthrope S01E02' => ['0|und||true|false', '2|en||true|false', '1|ja||false|false', '3|en|Forced (Signs only)|false|true', '4|en||true|false', '5|en|Dubtitle (SDH)|false|false'],
                'Armitage III S00E02' => ['0|und||true|false', '1|en||true|false', '2|en||false|false', '3|ja||false|false', '4|ja||false|false', '5|en||true|false'],
                'Better Call Saul S03E03' => ['0|und||true|false', '1|en|DTS-HD MA 5.1|true|false', '2|en|Commentary by Creator Peter Gould, Writer Gennifer Hutchison|false|false', '3|en|English (Forced)|false|true', '4|en|English|true|false', '5|en|English (SDH)|false|false', '6|en|English (Commentary)|false|false'],
            ],
            'Flags from Titles' => [
                'Misanthrope S01E02' => ['0|und||true|false', '1|ja||true|false', '2|en||false|false', '3|en|Forced (Signs only)|false|true', '4|en||true|false', '5|en|Dubtitle (SDH)|false|false'],
                'Armitage III S00E02' => ['0|und||true|false', '1|en||false|false', '2|en||false|false', '3|ja||false|false', '4|ja||true|false', '5|en||true|false'],
                'Better Call Saul S03E03' => ['0|und||true|false', '1|en|DTS-HD MA 5.1|true|false', '2|en|Commentary by Creator Peter Gould, Writer Gennifer Hutchison|false|false', '3|en|English (Forced)|true|true', '4|en|English|false|false', '5|en|English (SDH)|false|false', '6|en|English (Commentary)|false|false'],
            ],
            'Original Language First' => [
                'Misanthrope S01E02' => ['0|und||true|false', '1|ja||true|false', '2|en||false|false', '3|en|Forced (Signs only)|false|true', '4|en||true|false', '5|en|Dubtitle (SDH)|false|false'],
                'Armitage III S00E02' => ['0|und||true|false', '3|ja||true|false', '4|ja||false|false', '1|en||false|false', '2|en||false|false', '5|en||true|false'],
                'Better Call Saul S03E03' => ['0|und||true|false', '1|en|DTS-HD MA 5.1|true|false', '2|en|Commentary by Creator Peter Gould, Writer Gennifer Hutchison|false|false', '3|en|English (Forced)|true|true', '4|en|English|false|false', '5|en|English (SDH)|false|false', '6|en|English (Commentary)|false|false'],
            ],
        ];
    }

    /**
     * MediaInfo rows of three files in a copy of a large library, as `kind, stream_order, kind_order,
     * language, language_normalized, title, format, commercial, channels, default, forced`.
     *
     * @return array<string, array{original: string, tracks: list<array{string, int, int, ?string, ?string, ?string, string, ?string, ?int, bool, bool}>}>
     */
    private static function files(): array
    {
        return [
            // Media file 317483, a Japanese anime episode with an English dub.
            'Misanthrope S01E02' => ['original' => 'Japanese', 'tracks' => [
                ['video', 0, 0, null, null, null, 'HEVC', null, null, true, false],
                ['audio', 1, 0, 'ja', 'JA', null, 'E-AC-3', 'Dolby Digital Plus', 2, true, false],
                ['audio', 2, 1, 'en', 'EN', null, 'E-AC-3', 'Dolby Digital Plus', 2, false, false],
                ['text', 3, 0, 'en', 'EN', 'Forced (Signs only)', 'ASS', null, null, false, true],
                ['text', 4, 1, 'en', 'EN', null, 'ASS', null, null, true, false],
                ['text', 5, 2, 'en', 'EN', 'Dubtitle (SDH)', 'ASS', null, null, false, false],
            ]],
            // Media file 318995, English stereo and 5.1 before Japanese stereo and 5.1.
            'Armitage III S00E02' => ['original' => 'Japanese', 'tracks' => [
                ['video', 0, 0, null, null, null, 'HEVC', null, null, true, false],
                ['audio', 1, 0, 'en', 'EN', null, 'AAC', null, 2, false, false],
                ['audio', 2, 1, 'en', 'EN', null, 'AAC', null, 6, false, false],
                ['audio', 3, 2, 'ja', 'JA', null, 'AAC', null, 2, false, false],
                ['audio', 4, 3, 'ja', 'JA', null, 'AAC', null, 6, true, false],
                ['text', 5, 0, 'en', 'EN', null, 'ASS', null, null, true, false],
            ]],
            // Media file 558097, a Blu-ray remux with a commentary track and four subtitles.
            'Better Call Saul S03E03' => ['original' => 'English', 'tracks' => [
                ['video', 0, 0, null, null, null, 'HEVC', null, null, true, false],
                ['audio', 1, 0, 'en', 'EN', 'DTS-HD MA 5.1', 'DTS', 'DTS-HD Master Audio', 6, true, false],
                ['audio', 2, 1, 'en', 'EN', 'Commentary by Creator Peter Gould, Writer Gennifer Hutchison', 'AC-3', 'Dolby Digital', 2, false, false],
                ['text', 3, 0, 'en', 'EN', 'English (Forced)', 'PGS', null, null, true, true],
                ['text', 4, 1, 'en', 'EN', 'English', 'PGS', null, null, false, false],
                ['text', 5, 2, 'en', 'EN', 'English (SDH)', 'PGS', null, null, false, false],
                ['text', 6, 3, 'en', 'EN', 'English (Commentary)', 'PGS', null, null, false, false],
            ]],
        ];
    }

    /** @param array{original: string, tracks: list<array{string, int, int, ?string, ?string, ?string, string, ?string, ?int, bool, bool}>} $file */
    private function snapshot(array $file): TrackFileSnapshot
    {
        $video = [];
        $audio = [];
        $text = [];
        foreach ($file['tracks'] as [$kind, $order, $kindOrder, $language, $normalized, $title, $format, $commercial, $channels, $default, $forced]) {
            match ($kind) {
                'video' => $video[] = new MediaInfoVideo(streamOrder: $order, streamKindOrder: $kindOrder, uniqueId: 'uid-' . $order, format: $format, title: $title, language: $language, languageNormalized: $normalized, default: $default, forced: $forced),
                'audio' => $audio[] = new MediaInfoAudio(streamOrder: $order, streamKindOrder: $kindOrder, uniqueId: 'uid-' . $order, format: $format, formatCommercialIfAny: $commercial, channels: $channels, title: $title, language: $language, languageNormalized: $normalized, default: $default, forced: $forced),
                default => $text[] = new MediaInfoText(streamOrder: $order, streamKindOrder: $kindOrder, uniqueId: 'uid-' . $order, format: $format, title: $title, language: $language, languageNormalized: $normalized, default: $default, forced: $forced),
            };
        }
        $service = new TrackSnapshotService(
            new TrackLanguageNormalizer(new LanguageUtils()),
        );
        $result = $service->fromMediaInfo(new MediaInfoRecord(videoTracks: $video, audioTracks: $audio, textTracks: $text), 1, 'D:/media/file.mkv', 'mkv', $file['original']);
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }

    /** @param array<string, mixed> $raw */
    private function compileV2(TrackFileSnapshot $snapshot, array $raw): TrackCompilationPreview
    {
        $normalizer = new TrackLanguageNormalizer(new LanguageUtils());
        $parsed = (new TrackRecipeV2Parser($normalizer, new TrackCustomRuleParser()))->parse($raw);
        self::assertTrue($parsed->isSuccess(), $parsed->getMessage());
        $compiler = new TrackRecipeV2Compiler(
            $normalizer,
            new TrackRoleDetector(),
            new TrackConditionEvaluator(new TrackLanguageNormalizer(new LanguageUtils())),
            new TrackKeepSelector(),
            new TrackSortRuleSorter(),
            new TrackSafetyValidator(),
            new TrackTitleTransformer(),
        );

        return $compiler->compile($snapshot, [$parsed->getValue()], (new LanguageUtils())->getIso2ToNameMap());
    }

    /**
     * The kept tracks in output order, each as its stream order, language, title and the
     * default and forced flags it ends with.
     *
     * @return list<string>
     */
    private function summary(TrackCompilationPreview $preview): array
    {
        $summary = [];
        foreach ($preview->keptTracks() as $track) {
            $summary[] = implode('|', [
                (string) $track->source->streamOrder,
                $track->language,
                $track->title,
                var_export($track->projectedFlag('default'), true),
                var_export($track->projectedFlag('forced'), true),
            ]);
        }

        return $summary;
    }

    /**
     * The recipes of the starter track templates, by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function seeds(): array
    {
        $seeds = [];
        foreach (StarterPresetSeeder::STARTER_TRACK_TEMPLATES as $id) {
            $template = json_decode((string) file_get_contents(dirname(__DIR__, 5) . '/web/assets/templates/tracks/' . $id . '.json'), true, 32, JSON_THROW_ON_ERROR);
            self::assertIsArray($template);
            $seeds[Cast::toString($template['name'])] = Cast::toStringKeyedArray($template['config']);
        }

        return $seeds;
    }
}
