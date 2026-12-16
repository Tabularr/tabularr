<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;
use PresetSite\Catalog\Kind;
use PresetSite\Preview\CatalogBuilder;
use PresetSite\Preview\CatalogBuilderFactory;
use PresetSite\Preview\PreviewFrames;
use PresetSite\Preview\StrictLogger;
use SQLite3;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the invented library to every template the app ships, so each preview shows what its
 * preset does: a style marks a value and leaves one, a filter matches a file and leaves one, and a
 * column has a value somewhere.
 *
 * An app class that stops drawing a preset fails here, and so does a template the library shows
 * nothing of.
 */
final class PreviewLibraryCoverageTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string ROOT = __DIR__ . '/../../..';

    /** The time the library's ages count back from. Any time does, because every date is an age. */
    private const int NOW = 1_800_000_000;

    /** A time in 2023 for the test that looks for today's date. Counted back from it, no date of the library is ever today. */
    private const int LONG_AGO = 1_700_000_000;

    /**
     * Styles that mark every value their columns can hold, so none is left. Each gives its reason.
     * A preset whose every style asks only for a value, such as a bar or a scale, needs no entry.
     *
     * @var array<string, string>
     */
    private const array MARKS_EVERY_VALUE = [
        'bit-depth-colors'      => 'It colors 8 bits, and 10 and more.',
        'bitrate-bars'          => 'It draws a bar for every kind of title.',
        'completion-colors'     => 'It colors a complete title and an incomplete one.',
        'custom-format-score'   => 'It colors a score below zero, at zero, and above it.',
        'duration-bars'         => 'It draws a bar for every kind of title.',
        'file-size-bars'        => 'It draws a bar for every kind of title.',
        'height-colors'         => 'Its ranges cover every height.',
        'kind-colors'           => 'It colors each of the three kinds.',
        'monitor-colors'        => 'It marks monitored and not monitored.',
        'nfo-status-pills'      => 'It colors each status there is.',
        'parse-state-colors'    => 'It colors each state there is.',
        'quality-profile-pills' => 'Its last style takes every other profile.',
        'streamable-status'     => 'It marks yes and no.',
        'title-size-bars'       => 'It draws a bar for every kind of title.',
        'track-flag-dots'       => 'It marks yes and no.',
        'video-codec-colors'    => 'It colors each video codec there is, and a cover image is no video stream.',
        'yes-and-no-dots'       => 'It marks yes and no.',
        'yes-and-no-marks'      => 'It marks yes and no.',
    ];

    private static CatalogBuilder $builder;

    public static function setUpBeforeClass(): void
    {
        self::$builder = CatalogBuilderFactory::create(self::ROOT . '/presets', self::ROOT, new StrictLogger(), self::NOW);
    }

    public function testEveryRuleOfATagSetTagsATitleAndLeavesOne(): void
    {
        $preview = self::$builder->tagSetPreview();
        self::assertNotNull($preview, 'The checkout ships tag sets, so the build draws them.');
        $templates = array_values(array_filter(self::$builder->templates(), static fn(array $template): bool => $template['kind'] === Kind::TagSet));
        self::assertNotSame([], $templates);
        $problems = [];
        foreach ($templates as $template) {
            $set = self::$builder->tagSetOf($template);
            self::assertTrue($set->isSuccess(), $template['id'] . ': ' . $set->getMessage());
            $drawn = $preview->draw($set->getValue());
            self::assertTrue($drawn->isSuccess(), $template['id'] . ': ' . $drawn->getMessage());
            $titles = count($drawn->getValue()['titles']);
            foreach ($set->getValue()->rules as $position => $rule) {
                $count = count($drawn->getValue()['rules'][$position]['matching']);
                if ($count === 0 || $count === $titles) {
                    $problems[] = "{$template['id']}: {$rule->name} tags {$count} of {$titles} titles. Add a title it tells apart to presets/library.php.";
                }
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * Every date of the library counts back from the time it is given, so two builds of one commit write the same
     * bytes. A row the app's schema writes with the database's own clock would carry today instead.
     */
    public function testTheLibraryFileHoldsNoDateOfTheClock(): void
    {
        $file = $this->createTemporaryDirectory('preview-library') . '/preview.db';
        CatalogBuilderFactory::write($file, self::ROOT . '/presets', new StrictLogger(), self::LONG_AGO);

        $today = gmdate('Y-m-d');
        $found = [];
        $db    = new SQLite3($file, SQLITE3_OPEN_READONLY);
        $names = $db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'");
        while ($names !== false && is_array($table = $names->fetchArray(SQLITE3_NUM))) {
            $rows = $db->query('SELECT * FROM "' . Cast::toString($table[0]) . '"');
            while ($rows !== false && is_array($row = $rows->fetchArray(SQLITE3_ASSOC))) {
                foreach ($row as $column => $value) {
                    if (is_string($value) && str_contains($value, $today)) {
                        $found[] = Cast::toString($table[0]) . '.' . $column;
                    }
                }
            }
        }
        $db->close();

        self::assertSame([], array_values(array_unique($found)), 'These columns hold the date of the build and not one the library counts back from.');
    }

    public function testTheLibraryIsAboutFortyFiles(): void
    {
        self::assertGreaterThanOrEqual(36, self::$builder->files);
        self::assertLessThanOrEqual(44, self::$builder->files);
    }

    public function testEveryFilterMatchesAFileAndLeavesOne(): void
    {
        $problems = [];
        foreach ($this->templates(Kind::Filter) as $template) {
            $matches = self::$builder->preview()->matches($template['config']);
            self::assertTrue($matches->isSuccess(), $template['id'] . ': ' . $matches->getMessage());
            $count = count($matches->getValue());
            if ($count === 0 || $count === self::$builder->files) {
                $problems[] = "{$template['id']} matches {$count} of " . self::$builder->files . ' files. Add a file it tells apart to presets/library.php.';
            }
        }

        self::assertSame([], $problems);
    }

    public function testEveryStyleMarksAValueAndLeavesOne(): void
    {
        $problems = [];
        $unused   = self::MARKS_EVERY_VALUE;
        foreach ($this->templates(Kind::Style) as $template) {
            [$marked, $left] = $this->marks($template['config']);
            if ($marked === 0) {
                $problems[] = "{$template['id']} marks nothing. Add a file it marks to presets/library.php.";
            }
            if ($left > 0) {
                if (isset(self::MARKS_EVERY_VALUE[$template['id']])) {
                    continue;
                }
            } elseif (!isset(self::MARKS_EVERY_VALUE[$template['id']]) && !$this->asksOnlyForAValue($template['config'])) {
                $problems[] = "{$template['id']} marks every value. Add one it leaves to presets/library.php, or give the reason in MARKS_EVERY_VALUE.";
            }
            unset($unused[$template['id']]);
        }

        self::assertSame([], $problems);
        self::assertSame([], array_keys($unused), 'These no longer mark every value, or are no template. Remove them from MARKS_EVERY_VALUE.');
    }

    public function testEveryColumnShowsAValue(): void
    {
        $problems = [];
        foreach ($this->templates(Kind::Column) as $template) {
            $table = self::$builder->preview()->table($template['config'])->getValue();
            self::assertGreaterThan(3, count($table->columns), $template['id']);
            foreach ($table->columns as $position => $column) {
                if (array_all($table->rows, static fn(array $row): bool => PreviewFrames::isEmpty($row['cells'][$position]))) {
                    $problems[] = "{$template['id']} shows nothing under {$column['key']}. Give a file of presets/library.php a value.";
                }
            }
        }

        self::assertSame([], $problems);
    }

    /**
     * Whether every style of a preset marks whatever value there is.
     *
     * @param array<int|string, mixed> $config
     */
    private function asksOnlyForAValue(array $config): bool
    {
        return array_all(
            Cast::toList($config['styles'] ?? null),
            static fn(mixed $style): bool => is_array($style) && ($style['operator'] ?? '') === 'is_not_null' && ($style['when'] ?? []) === [],
        );
    }

    /**
     * How many values a style preset draws in its columns, and how many it leaves as they are.
     *
     * @param array<int|string, mixed> $config
     * @return array{0: int, 1: int}
     */
    private function marks(array $config): array
    {
        $keys = [];
        foreach (Cast::toList($config['styles'] ?? null) as $style) {
            foreach (Cast::toList(Cast::toStringKeyedArray($style)['columns'] ?? null) as $column) {
                $column = Cast::toStringKeyedArray($column);
                $keys[] = ['key' => Cast::toString($column['source'] ?? '') . '.' . Cast::toString($column['field'] ?? '')];
            }
        }
        $table  = self::$builder->preview()->table($keys, $config)->getValue();
        $marked = 0;
        $left   = 0;
        foreach ($table->rows as $row) {
            foreach ($row['cells'] as $cell) {
                foreach (PreviewFrames::parts($cell) as $part) {
                    if (PreviewFrames::isMarked($part)) {
                        $marked++;
                    } elseif (!PreviewFrames::isEmpty($part)) {
                        $left++;
                    }
                }
            }
        }

        return [$marked, $left];
    }

    /**
     * @return list<array{kind: Kind, id: string, name: string, category: string, description: string, keywords: list<string>, config: array<int|string, mixed>}>
     */
    private function templates(Kind $kind): array
    {
        $templates = array_values(array_filter(self::$builder->templates(), static fn(array $template): bool => $template['kind'] === $kind));
        self::assertGreaterThan(10, count($templates), 'Too few templates were found, so this test checks nothing.');

        return $templates;
    }
}
