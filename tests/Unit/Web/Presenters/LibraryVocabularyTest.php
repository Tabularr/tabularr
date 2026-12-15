<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\MediaTableMetadata;
use App\Web\Presenters\HeaderLabelResolver;
use App\Web\Presenters\LibraryVocabulary;
use PHPUnit\Framework\TestCase;

final class LibraryVocabularyTest extends TestCase
{
    public function testEverySharedCatalogUsesTelevisionLabelsWithoutChangingKeys(): void
    {
        $vocabulary = new LibraryVocabulary(false);
        $filters = $vocabulary->catalog(MediaTableMetadata::filterBuilderCatalog());
        $groups = $vocabulary->catalog(MediaColumnReferenceCatalog::groupedBuilderOptions());
        $columns = $vocabulary->columns();

        foreach ([$filters, $groups, $columns] as $catalog) {
            $encoded = json_encode($catalog, JSON_THROW_ON_ERROR);
            // Stored default names are supplied separately to identify customized labels.
            $labels = [];
            array_walk_recursive($catalog, static function ($value, $key) use (&$labels): void {
                if ($key === 'label' || $key === 'group_label') {
                    self::assertIsString($value);
                    $labels[] = $value;
                }
            });
            self::assertStringNotContainsString(' / Disc', implode('|', $labels));
            self::assertStringNotContainsString(' / Track', implode('|', $labels));
            self::assertStringContainsString('volume', $encoded);
        }

        $byGroup = [];
        foreach ($filters as $group) {
            self::assertIsArray($group);
            self::assertIsString($group['group']);
            $byGroup[$group['group']] = $group;
        }
        self::assertSame('Season', $byGroup['volume']['label']);
        self::assertSame('Episode', $byGroup['entry']['label']);
        self::assertSame('Media Manager Season', $byGroup['mediamanager_volume']['label']);
        self::assertSame('Plex Episode', $byGroup['plex_entry']['label']);
        self::assertSame('Jellyfin Season', $byGroup['jellyfin_volume']['label']);
        self::assertSame('Emby Episode', $byGroup['emby_entry']['label']);
        self::assertSame('Calc: Season', $byGroup['calc_volume']['label']);
        self::assertSame(array_column(MediaTableMetadata::filterBuilderCatalog(), 'group'), array_column($filters, 'group'));
        self::assertSame(array_keys(MediaColumnReferenceCatalog::columns()), array_column($columns, 'key'));
        self::assertSame('Season / Disc', MediaColumnReferenceCatalog::groupLabel('volume'));
    }

    public function testMusicRetainsSharedVocabulary(): void
    {
        $vocabulary = new LibraryVocabulary(true);
        self::assertSame('Season / Disc', $vocabulary->label('Season / Disc'));
        self::assertSame('Episode / Track', $vocabulary->label('Episode / Track'));
        self::assertSame('Seasons / Discs', $vocabulary->label('Seasons / Discs'));
    }

    /**
     * Libraries that hold music and no series name the groups Disc and Track, in the builders'
     * groups, their columns, and the Calc groups, because no row of such a table is a season or
     * an episode. The source's name stays in front.
     */
    public function testMusicWithoutSeriesReadsDiscAndTrack(): void
    {
        $vocabulary = new LibraryVocabulary(hasMusic: true, hasSeries: false);
        $byGroup = [];
        foreach ($vocabulary->catalog(MediaTableMetadata::filterBuilderCatalog()) as $group) {
            self::assertIsArray($group);
            self::assertIsString($group['group']);
            $byGroup[$group['group']] = $group;
        }

        self::assertSame('Disc', $byGroup['volume']['label']);
        self::assertSame('Track', $byGroup['entry']['label']);
        self::assertSame('Media Manager Disc', $byGroup['mediamanager_volume']['label']);
        self::assertSame('Plex Track', $byGroup['plex_entry']['label']);
        self::assertSame('Calc: Disc', $byGroup['calc_volume']['label']);
        self::assertSame('Discs', $vocabulary->label('Seasons / Discs'));
        self::assertSame('Disc + Track', $vocabulary->label('Season / Disc + Episode / Track'));
        $labels = [];
        array_walk_recursive($byGroup, static function ($value, $key) use (&$labels): void {
            if ($key === 'label') {
                self::assertIsString($value);
                $labels[] = $value;
            }
        });
        // A provider's own season, such as TheTVDB Season, is a season whatever the libraries hold.
        self::assertStringNotContainsString('Season / ', implode('|', $labels));
        self::assertStringNotContainsString('Episode / ', implode('|', $labels));
        self::assertStringNotContainsString(' / Disc', implode('|', $labels));
    }

    /** Series and music together keep both names, and series alone, or no music, read Season and Episode. */
    public function testOnlyATableOfSeriesAndMusicNamesBoth(): void
    {
        self::assertSame('Season / Disc', (new LibraryVocabulary(hasMusic: true, hasSeries: true))->label('Season / Disc'));
        self::assertSame('Season', (new LibraryVocabulary(hasMusic: false, hasSeries: true))->label('Season / Disc'));
        self::assertSame('Episode', (new LibraryVocabulary(hasMusic: false, hasSeries: false))->label('Episode / Track'));
    }

    /** A header saved under any of the three names is a default, so it follows the libraries. */
    public function testAHeaderSavedUnderTheMusicNameFollowsTheLibraries(): void
    {
        $catalog = (new LibraryVocabulary(hasMusic: false, hasSeries: true))->catalog(['label' => 'Season / Disc + Episode / Track']);

        self::assertSame(['Season / Disc + Episode / Track', 'Season + Episode', 'Disc + Track'], $catalog['default_labels']);
    }

    public function testSavedDefaultsAdaptBothWaysAndCustomLabelsStayUntouched(): void
    {
        $key = 'entry.volume_plus_entry';
        foreach ([false, true] as $hasMusic) {
            $metadata = [];
            foreach ((new LibraryVocabulary($hasMusic))->columns() as $column) {
                self::assertIsString($column['key']);
                $metadata[$column['key']] = $column;
            }
            $default = $hasMusic ? 'Season / Disc + Episode / Track' : 'Season + Episode';
            $group = $hasMusic ? 'Episode / Track' : 'Episode';
            foreach (['', 'Season / Disc + Episode / Track', 'Season + Episode'] as $savedLabel) {
                $resolved = (new HeaderLabelResolver())->resolve([$key], [$key => ['label' => $savedLabel]], $metadata);
                self::assertSame($default, $resolved[$key]['label']);
                self::assertSame($group . ': ' . $default, $resolved[$key]['tooltip']);
            }
            $resolved = (new HeaderLabelResolver())->resolve([$key], [$key => ['label' => 'My Season / Disc']], $metadata);
            self::assertSame('My Season / Disc', $resolved[$key]['label']);
            $calculated = (new HeaderLabelResolver())->resolve(['calc_volume.avg_file_size'], [], $metadata);
            self::assertStringStartsWith($hasMusic ? 'Calculated Season / Disc:' : 'Calculated Season:', $calculated['calc_volume.avg_file_size']['tooltip']);
        }
    }

    /**
     * A column preset stores the label its column had when it was saved, so a header the builder
     * filled in before a rename shows the new label, with and without music in the library.
     */
    public function testAHeaderSavedUnderAFormerLabelShowsTheCurrentOne(): void
    {
        foreach ([true, false] as $hasMusic) {
            $columns = [];
            foreach ((new LibraryVocabulary($hasMusic))->columns() as $column) {
                $columns[\App\Core\Utils\Cast::toString($column['key'])] = $column;
            }
            $config = ['file.file_mtime' => ['key' => 'file.file_mtime', 'label' => 'File Mtime']];

            $labels = (new HeaderLabelResolver())->resolve(['file.file_mtime'], $config, $columns);

            self::assertSame('File Modified', $labels['file.file_mtime']['label']);
        }
    }

    /** A label a person typed is theirs, so it stays, and a former label does not displace the television one. */
    public function testFormerLabelsJoinTheTelevisionDefaultsWithoutReplacingThem(): void
    {
        $catalog = (new LibraryVocabulary(false))->catalog([
            'label' => 'Season / Disc + Episode / Track',
            'default_labels' => ['Old Name'],
        ]);

        self::assertSame(['Old Name', 'Season / Disc + Episode / Track', 'Season + Episode', 'Disc + Track'], $catalog['default_labels']);
    }

    /**
     * Series Completion counts the seasons of a series, so its Seasons header stays in every library,
     * and the tooltip still says the column's whole name. A Seasons / Discs or Discs header, which the
     * column builder writes, is still a default that follows the libraries.
     */
    public function testTheSeasonsHeaderOfAShippedPresetStaysInEveryLibrary(): void
    {
        $key = 'calc_title.volume_count';
        foreach ([[true, true, 'Seasons / Discs'], [false, true, 'Seasons'], [true, false, 'Discs']] as [$hasMusic, $hasSeries, $name]) {
            $columns = [];
            foreach ((new LibraryVocabulary($hasMusic, $hasSeries))->columns() as $column) {
                $columns[\App\Core\Utils\Cast::toString($column['key'])] = $column;
            }
            $header = static fn(string $saved): array => (new HeaderLabelResolver())->resolve([$key], [$key => ['label' => $saved]], $columns)[$key];

            self::assertSame(['label' => 'Seasons', 'tooltip' => 'Calculated Title: ' . $name], $header('Seasons'));
            self::assertSame([$name, $name], [$header('Seasons / Discs')['label'], $header('Discs')['label']]);
        }
    }
}
