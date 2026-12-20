<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Tasks\Execution\TaskRegistry;
use App\Web\Config\TaskResultColumns;
use App\Web\Presenters\HeaderLabelResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\ReadsFolders;

/**
 * The header-label contract: bare when unambiguous, qualified when not, and never
 * overriding what the user typed.
 *
 * Metadata rows are built from the real catalog ({@see catalogRow()}) rather than
 * hand-written, so a label these tests assert on is the label the table actually shows.
 * A drifting catalog label fails here loudly instead of quietly making the fixture the
 * only place the old name still exists.
 */
#[ReadsFolders('web/assets/templates/column')]
final class HeaderLabelResolverTest extends TestCase
{
    private const string TEMPLATES = __DIR__ . '/../../../../web/assets/templates/column/';
    private const string MEDIA_TRACKS_TEMPLATE = self::TEMPLATES . 'media-tracks.json';

    public function testAnUncontestedLabelStaysBare(): void
    {
        $resolved = $this->resolve(['video.format', 'file.filename']);

        self::assertSame('Format', $resolved['video.format']['label']);
        self::assertSame('Filename', $resolved['file.filename']['label']);
    }

    public function testTwoGroupsSharingALabelBothGetQualified(): void
    {
        $resolved = $this->resolve(['video.format', 'audio.format']);

        self::assertSame('V:Format', $resolved['video.format']['label']);
        self::assertSame('A:Format', $resolved['audio.format']['label']);
    }

    public function testOnlyTheCollidingColumnsAreQualified(): void
    {
        $resolved = $this->resolve(['video.format', 'audio.format', 'file.filename']);

        self::assertSame('V:Format', $resolved['video.format']['label']);
        self::assertSame('A:Format', $resolved['audio.format']['label']);
        self::assertSame('Filename', $resolved['file.filename']['label'], 'A column with no rival must stay bare.');
    }

    public function testAThreeWayCollisionAcrossFamiliesUsesTheShortFamilyTag(): void
    {
        $resolved = $this->resolve(['title.genres', 'plex_title.genres', 'mediamanager_title.genres']);

        self::assertSame('T:Genres', $resolved['title.genres']['label']);
        self::assertSame('Plex:Genres', $resolved['plex_title.genres']['label']);
        self::assertSame('MM:Genres', $resolved['mediamanager_title.genres']['label']);
    }

    /**
     * "Format" is the worst real case in the catalog. Four mediainfo groups define it.
     * All four are separable at level 1, so none of them has to spend the longer tag.
     */
    public function testTheFourWayFormatCollisionStaysOnShortTags(): void
    {
        $resolved = $this->resolve(['general.format', 'video.format', 'audio.format', 'text.format']);

        self::assertSame('G:Format', $resolved['general.format']['label']);
        self::assertSame('V:Format', $resolved['video.format']['label']);
        self::assertSame('A:Format', $resolved['audio.format']['label']);
        self::assertSame('S:Format', $resolved['text.format']['label']);
    }

    /**
     * Two grains of the *same* service collide on the family tag ("Plex" twice), so both
     * escalate to the grain-qualified tag. This is the case the second level exists for.
     */
    public function testTwoGrainsOfOneServiceEscalateToTheGrainTag(): void
    {
        $resolved = $this->resolve(['plex_title.summary', 'plex_entry.summary']);

        self::assertSame('Plex-T:Summary', $resolved['plex_title.summary']['label']);
        self::assertSame('Plex-E:Summary', $resolved['plex_entry.summary']['label']);
    }

    /**
     * Escalation is per-tag, not per-collision: the two Plex columns need their grains
     * spelled out, but Jellyfin is alone in the set and stays on the short tag.
     */
    public function testOnlyTheDuplicatedFamilyEscalates(): void
    {
        $resolved = $this->resolve(['plex_title.summary', 'plex_entry.summary', 'jellyfin_title.summary']);

        self::assertSame('Plex-T:Summary', $resolved['plex_title.summary']['label']);
        self::assertSame('Plex-E:Summary', $resolved['plex_entry.summary']['label']);
        self::assertSame('JF:Summary', $resolved['jellyfin_title.summary']['label']);
    }

    public function testACustomLabelIsNeverRewritten(): void
    {
        $resolved = $this->resolve(
            ['video.format', 'audio.format'],
            ['audio.format' => 'Sound Format'],
        );

        self::assertSame('Sound Format', $resolved['audio.format']['label']);
    }

    /**
     * The custom label removed the clash, so its neighbor has nothing to disambiguate
     * against and goes back to being bare.
     */
    public function testRenamingOneColumnLeavesTheOtherBare(): void
    {
        $resolved = $this->resolve(
            ['video.format', 'audio.format'],
            ['audio.format' => 'Sound Format'],
        );

        self::assertSame('Format', $resolved['video.format']['label']);
    }

    /**
     * A user who renames "Codec ID" to "Format" has manufactured a collision with the
     * real Format column. The typed label is still left alone. But it does not get to
     * hide the ambiguity, so the default-labeled sibling qualifies itself.
     */
    public function testACustomLabelStillCountsTowardACollision(): void
    {
        $resolved = $this->resolve(
            ['video.format', 'audio.codec_id'],
            ['audio.codec_id' => 'Format'],
        );

        self::assertSame('V:Format', $resolved['video.format']['label']);
        self::assertSame('Format', $resolved['audio.codec_id']['label']);
    }

    public function testCollisionDetectionIgnoresCase(): void
    {
        $resolved = $this->resolve(
            ['video.format', 'audio.format'],
            ['audio.format' => 'format'],
        );

        self::assertSame('V:Format', $resolved['video.format']['label'], 'A differently-cased twin still reads as ambiguous.');
        self::assertSame('format', $resolved['audio.format']['label']);
    }

    /**
     * The builder stores the catalog default into every saved config, so a config that
     * merely repeats the default must be treated as "not customized". Otherwise every
     * saved preset would be exempt from qualification and the feature would be dead for
     * exactly the presets that need it.
     */
    public function testAConfigThatRepeatsTheCatalogDefaultIsTreatedAsDefault(): void
    {
        $resolved = $this->resolve(
            ['video.format', 'audio.format'],
            ['video.format' => 'Format', 'audio.format' => 'Format'],
        );

        self::assertSame('V:Format', $resolved['video.format']['label']);
        self::assertSame('A:Format', $resolved['audio.format']['label']);
    }

    public function testEveryColumnCarriesAnIdentityTooltip(): void
    {
        $resolved = $this->resolve(['video.format', 'plex_title.rating_audience']);

        self::assertSame('Video: Format', $resolved['video.format']['tooltip']);
        self::assertSame('Plex Title: Rating Audience', $resolved['plex_title.rating_audience']['tooltip']);
    }

    /**
     * A calculated column's builder-facing group heading is prefixed ("Calc: Season /
     * Disc"). A tooltip spells that identity out instead, so it
     * says the whole thing. An average across a season is not a column on one.
     */
    public function testACalculatedColumnsTooltipSaysItIsCalculated(): void
    {
        $resolved = $this->resolve(['calc_volume.avg_file_size']);

        self::assertSame('Calculated Season / Disc: Season / Disc Avg Size', $resolved['calc_volume.avg_file_size']['tooltip']);
    }

    /** A field whose name does not say what it counts adds its help text under the identity. */
    public function testATooltipEndsWithTheFieldsHelpText(): void
    {
        $resolved = $this->resolve(['calc_entry.media_file_count', 'calc_volume.file_count']);

        self::assertSame(
            "Calculated Episode / Track: Media Files on This Episode / Track\n"
            . 'Counts the video or audio files of one episode or track, so 2 means two copies or two parts. For a file that holds several episodes, it counts the files of all of them. To find such a file, use Episodes in File.',
            $resolved['calc_entry.media_file_count']['tooltip'],
        );
        self::assertSame('Calculated Season / Disc: Files in Season / Disc', $resolved['calc_volume.file_count']['tooltip']);
    }

    /** The tooltip is the way back from a renamed column to what it actually is. */
    public function testTheTooltipReportsTheCatalogLabelNotTheCustomOne(): void
    {
        $resolved = $this->resolve(['audio.format'], ['audio.format' => 'Sound Format']);

        self::assertSame('Audio: Format', $resolved['audio.format']['tooltip']);
    }

    public function testAnUnknownColumnFallsBackToItsKeyAndIsLeftBare(): void
    {
        $resolver = new HeaderLabelResolver();
        $resolved = $resolver->resolve(['mystery.column', 'video.format'], [], ['video.format' => $this->catalogRow('video.format')]);

        self::assertSame('mystery.column', $resolved['mystery.column']['label']);
        self::assertSame('mystery.column', $resolved['mystery.column']['tooltip']);
    }

    /**
     * A column with no catalog row cannot be qualified (there is no group to name), but
     * it must not drag its rival down with it. The known side still qualifies.
     */
    public function testAnUnknownColumnDoesNotBlockItsRivalFromQualifying(): void
    {
        $resolver = new HeaderLabelResolver();
        $metadata = ['video.format' => $this->catalogRow('video.format')];
        $resolved = $resolver->resolve(
            ['video.format', 'mystery.column'],
            ['mystery.column' => ['key' => 'mystery.column', 'label' => 'Format']],
            $metadata,
        );

        self::assertSame('V:Format', $resolved['video.format']['label']);
        self::assertSame('Format', $resolved['mystery.column']['label']);
    }

    /**
     * The builder's "duplicate row" action can place one column twice. Two headers
     * reading "Format" are then the same column, not an ambiguity, so neither is
     * qualified. There is nothing to tell apart.
     */
    public function testAColumnPlacedTwiceDoesNotCollideWithItself(): void
    {
        $resolved = $this->resolve(['video.format', 'video.format']);

        self::assertSame('Format', $resolved['video.format']['label']);
    }

    /**
     * A task-result column is synthetic. It has no catalog row, and its config carries
     * its label under `meta` (built here by the real {@see TaskResultColumns} so the
     * fixture cannot drift from the shape the results view actually injects). The header
     * must say the declared label, never the raw `task_result.*` key, and the tooltip
     * names the block the column belongs to.
     */
    public function testATaskResultColumnUsesItsDeclaredLabelAndTooltip(): void
    {
        $resolved = (new HeaderLabelResolver())->resolve(
            ['task_result.language_layout'],
            ['task_result.language_layout' => $this->taskResultConfig('language_layout', 'Language Layout')],
            [],
        );

        self::assertSame('Language Layout', $resolved['task_result.language_layout']['label']);
        self::assertSame('Task run values: Language Layout', $resolved['task_result.language_layout']['tooltip']);
    }

    /**
     * A declared task-result label joins collision detection like any other visible
     * label. Its catalog-backed twin qualifies itself. But the task-result column has
     * no group tag, so it is never qualified itself.
     */
    public function testATaskResultLabelCountsTowardACollisionButIsNeverQualified(): void
    {
        $resolver = new HeaderLabelResolver();
        $resolved = $resolver->resolve(
            ['video.format', 'task_result.format'],
            [
                'video.format'       => ['key' => 'video.format', 'label' => 'Format'],
                'task_result.format' => $this->taskResultConfig('format', 'Format'),
            ],
            ['video.format' => $this->catalogRow('video.format')],
        );

        self::assertSame('V:Format', $resolved['video.format']['label']);
        self::assertSame('Format', $resolved['task_result.format']['label']);
    }

    public function testResolutionCoversEveryVisibleColumnInOrder(): void
    {
        $keys = ['file.filename', 'video.format', 'audio.format'];

        self::assertSame($keys, array_keys($this->resolve($keys)));
    }

    /**
     * The Media Tracks preset names both language columns "Language", a shorter name than the
     * catalog's "Language Normalized", so the header shows the track tag beside them as it does
     * beside "A:Format" and "S:Format". The labels are read from the shipped template, which
     * is what a new install seeds and what an install that already has the preset holds.
     */
    public function testTheMediaTracksLanguageColumnsBothShowTheirTrackTag(): void
    {
        $template = json_decode((string) file_get_contents(self::MEDIA_TRACKS_TEMPLATE), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        $config = $template['config'] ?? null;
        self::assertIsArray($config);

        $keys = [];
        $labels = [];
        foreach ($config as $column) {
            self::assertIsArray($column);
            $key = $column['key'] ?? null;
            $label = $column['label'] ?? null;
            self::assertIsString($key);
            self::assertIsString($label);
            $keys[] = $key;
            $labels[$key] = $label;
        }

        $resolved = $this->resolve($keys, $labels);

        self::assertSame('A:Language', $resolved['audio.language_normalized']['label']);
        self::assertSame('S:Language', $resolved['text.language_normalized']['label']);
        self::assertSame('A:Format', $resolved['audio.format']['label']);
        self::assertSame('S:Format', $resolved['text.format']['label']);
    }

    public function testALanguageLabelAPersonTypedStaysAsTyped(): void
    {
        $resolved = $this->resolve(
            ['audio.language_normalized', 'text.language_normalized'],
            ['audio.language_normalized' => 'Sprache', 'text.language_normalized' => 'Sprache'],
        );

        self::assertSame('Sprache', $resolved['audio.language_normalized']['label']);
        self::assertSame('Sprache', $resolved['text.language_normalized']['label']);
    }

    public function testALanguageColumnAloneStaysBare(): void
    {
        $resolved = $this->resolve(['audio.language_normalized'], ['audio.language_normalized' => 'Language']);

        self::assertSame('Language', $resolved['audio.language_normalized']['label']);
    }

    /**
     * The media server presets head the audience's rating Audience, so two of those columns in one
     * table say which server each is from.
     */
    public function testTheAudienceColumnsOfTheMediaServersTakeTheirServersTag(): void
    {
        $labels = ['plex_title.rating_audience' => 'Audience', 'jellyfin_title.rating_audience' => 'Audience', 'emby_title.rating_audience' => 'Audience'];
        $resolved = $this->resolve(array_keys($labels), $labels);

        self::assertSame(['Plex:Audience', 'JF:Audience', 'Emby:Audience'], array_column($resolved, 'label'));
        self::assertSame('Audience', $this->resolve(['plex_title.rating_audience'], $labels)['plex_title.rating_audience']['label']);
    }

    /**
     * A label that starts with a tag stays as it is beside a column of the same label, even where a
     * preset's label counts as the column's own name, so no header reads A:A:Tracks or Calc:A:Languages.
     */
    public function testALabelThatCarriesATagNeverTakesASecondOne(): void
    {
        $metadata = [];
        $configs = [];
        foreach (['calc_audio.language_count', 'calc_volume.distinct_audio_language_count'] as $key) {
            $metadata[$key] = ['preset_labels' => ['A:Languages']] + $this->catalogRow($key);
            $configs[$key] = ['key' => $key, 'label' => 'A:Languages'];
        }

        $resolved = (new HeaderLabelResolver())->resolve(array_keys($configs), $configs, $metadata);

        self::assertSame(['A:Languages', 'A:Languages'], array_column($resolved, 'label'));
        self::assertCount(2, array_unique(array_column($resolved, 'tooltip')), 'The tooltips still tell the two columns apart.');
    }

    /** @return iterable<string, array{string}> */
    public static function columnTemplates(): iterable
    {
        foreach (glob(self::TEMPLATES . '*.json') ?: [] as $path) {
            yield basename($path) => [$path];
        }
    }

    /**
     * Every shipped template drawn with its headers together: no header carries two tags, a label
     * that the template tags itself keeps that tag, and the tooltip states the column's catalog name,
     * which a short header leaves out.
     */
    #[DataProvider('columnTemplates')]
    public function testEveryShippedHeaderCarriesOneTagAtMostAndItsFullNameInTheTooltip(string $path): void
    {
        $template = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($template);
        $labels = [];
        foreach ((array) ($template['config'] ?? []) as $column) {
            self::assertIsArray($column);
            $key = $column['key'] ?? null;
            $label = $column['label'] ?? null;
            self::assertIsString($key);
            self::assertIsString($label);
            $labels[$key] = $label;
        }
        self::assertNotSame([], $labels);

        foreach ($this->resolve(array_keys($labels), $labels) as $key => $header) {
            self::assertLessThanOrEqual(1, substr_count($header['label'], ':'), $header['label']);
            if (str_contains($labels[$key], ':')) {
                self::assertSame($labels[$key], $header['label']);
            }
            $name = $this->catalogRow($key)['label'] ?? null;
            self::assertIsString($name);
            // A field with a help text has it on the line below its name.
            self::assertStringEndsWith(': ' . $name, explode("\n", $header['tooltip'])[0], $header['label']);
        }
    }

    /**
     * @param  list<string>          $columnKeys
     * @param  array<string, string> $customLabels
     * @return array<string, array{label: string, tooltip: string}>
     */
    private function resolve(array $columnKeys, array $customLabels = []): array
    {
        $metadata = [];
        $configs = [];
        foreach ($columnKeys as $key) {
            $metadata[$key] = $this->catalogRow($key);
            // Mirrors the column builder, which writes the catalog default into every
            // saved config when the user leaves the name field empty.
            $configs[$key] = [
                'key'   => $key,
                'label' => $customLabels[$key] ?? $metadata[$key]['label'],
            ];
        }

        return (new HeaderLabelResolver())->resolve($columnKeys, $configs, $metadata);
    }

    /**
     * One synthetic column config in the exact shape the results view injects.
     *
     * @return array<string, mixed>
     */
    private function taskResultConfig(string $key, string $label): array
    {
        $configs = (new TaskResultColumns(new TaskRegistry()))->toPresetColumnsFor([
            ['key' => $key, 'label' => $label, 'type' => 'text', 'scope' => 'file'],
        ]);

        return $configs[0];
    }

    /** @return array<string, mixed> */
    private function catalogRow(string $key): array
    {
        $columns = MediaColumnReferenceCatalog::columns();
        self::assertArrayHasKey($key, $columns, "Fixture references a column the catalog does not define: {$key}");

        return $columns[$key];
    }
}
