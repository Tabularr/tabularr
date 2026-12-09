<?php

declare(strict_types=1);

namespace Tests\Unit\Web\PresetPreview;

use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\RowCast;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaInfo\Display\MediaInfoDisplayLabels;
use App\MediaInfo\StillImageFormat;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaTableRow;
use App\Web\PresetPreview\PresetPreview;
use App\Web\PresetPreview\PresetPreviewFactory;
use App\Web\PresetPreview\PreviewLibrary;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\FilterValueConditions;
use App\Web\Query\FilterValueMatch;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\MediaRowColumnResolver;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Preview\LibrarySeeder;
use Tests\Support\Logging\SpyLogger;

/**
 * Holds that a style and a filter on a track's format answer a condition the same way, whether the
 * condition names the value mediainfo stored or the label the table shows for it.
 *
 * The tracks of the invented library take stored formats whose labels differ from them, such as
 * MPEG Audio of each layer, MLP FBA, UTF-8 and S_TEXT/WEBVTT, beside raw values that read like a
 * label. Each operator and value is checked against a slow answer: a track answers a positive
 * condition when its stored value or its label does, as {@see FilterValueMatch} reads one value.
 */
final class TranslatedTrackValuesTest extends TestCase
{
    /**
     * The stored format and profile each track takes in turn, per kind.
     *
     * @var array<string, list<array{0: string, 1: string|null}>>
     */
    private const array STORED = [
        'audio' => [
            ['MPEG Audio', 'Layer 3'], ['MPEG Audio', 'Layer 2'], ['MPEG Audio', 'Layer 1'], ['MPEG Audio', null],
            ['MPEG Audio', ' Layer 3 '], ['MLP FBA', null], ['DTS LBR', null], ['TrueHD', null], ['MP3', null],
            ['mp3', 'Layer 3'], ['AAC', 'LC'], ['DTS', null], ['50%_off', null],
        ],
        'video' => [['V_MJPEG', null], ['V_QUICKTIME', null], ['MJPEG', null], ['HEVC', 'Main 10'], ['AVC', 'High']],
        'text'  => [['UTF-8', null], ['SubRip', null], ['SRT', null], ['S_TEXT/WEBVTT', null], ['WebVTT', null], ['PGS', null], ['ASS', null]],
    ];

    /** @var array<string, list<string>> The values a condition names, per kind. */
    private const array ASKED = [
        'audio' => ['MPEG Audio', 'MP3', 'mp3', 'MP2', 'MP1', 'TrueHD', 'MLP FBA', 'DTS', 'DTS Express', 'Express', 'MP', 'P3', 'Audio', 'LBR', 'true', '%', '_', '50%'],
        'video' => ['V_MJPEG', 'MJPEG', 'mjpeg', 'QuickTime', 'V_QUICKTIME', 'Quick', 'JPEG', 'V_', 'HEVC'],
        'text'  => ['UTF-8', 'SRT', 'srt', 'SubRip', 'WebVTT', 'S_TEXT/WEBVTT', 'VTT', 'S_', 'Rip', 'PGS'],
    ];

    /** The operators a format column takes that read a value. */
    private const array OPERATORS = ['eq', 'neq', 'contains', 'not_contains'];

    private PreviewLibrary $library;

    private PresetPreview $preview;

    /** @var array<string, array<int, list<array{0: string, 1: string|null}>>> Each file's tracks per kind, in the cell's order. */
    private array $tracks = [];

    protected function setUp(): void
    {
        $logger = new SpyLogger();
        $this->library = new PreviewLibrary(new SqliteConnection(':memory:'));
        (new CurrentSchema($this->library, new SchemaDdlOperations($this->library, $logger)))->create();
        /** @var array{titles: array<string, array<string, mixed>>, files: list<array<string, mixed>>} $rows */
        $rows = require dirname(__DIR__, 4) . '/presets/library.php';
        (new LibrarySeeder($this->library->getDb(), 1_790_000_000))->seed($rows);
        $this->preview = PresetPreviewFactory::create($this->library, $logger);

        $db = $this->library->getDb();
        foreach (self::STORED as $kind => $stored) {
            $table = 'mediainfo_' . $kind . '_tracks';
            $ids = [];
            $result = $db->query("SELECT id FROM {$table} ORDER BY id");
            self::assertNotFalse($result);
            while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
                $ids[] = RowCast::int($row[0] ?? null);
            }
            unset($result);
            self::assertGreaterThan(count($stored), count($ids), 'The invented library has too few ' . $kind . ' tracks to try every stored value.');
            $profiled = $kind !== 'text';
            $update = $db->prepare("UPDATE {$table} SET format = :format" . ($profiled ? ', format_profile = :profile' : '') . ' WHERE id = :id');
            self::assertNotFalse($update, $db->lastErrorMsg());
            foreach ($ids as $position => $id) {
                [$format, $profile] = $stored[$position % count($stored)];
                $update->bindValue(':format', $format, SQLITE3_TEXT);
                if ($profiled) {
                    $update->bindValue(':profile', $profile, $profile === null ? SQLITE3_NULL : SQLITE3_TEXT);
                }
                $update->bindValue(':id', $id, SQLITE3_INTEGER);
                self::assertNotFalse($update->execute());
                $update->reset();
            }
            $read = $db->query('SELECT media_file_id, format, ' . ($profiled ? 'format_profile' : 'NULL') . " AS format_profile FROM {$table} ORDER BY media_file_id, COALESCE(stream_order, id), id");
            self::assertNotFalse($read);
            while (($row = $read->fetchArray(SQLITE3_ASSOC)) !== false) {
                $format = RowCast::string($row['format'] ?? null);
                // The Video section reads the video streams alone, so a cover image track, such as
                // an MJPEG one, is in no cell, no style, and no filter of it.
                if ($kind === 'video' && StillImageFormat::isImage($format)) {
                    continue;
                }
                $this->tracks[$kind][RowCast::int($row['media_file_id'] ?? null)][] = [$format, RowCast::nullableString($row['format_profile'] ?? null)];
            }
        }
    }

    protected function tearDown(): void
    {
        $this->library->getDb()->close();
    }

    /** @return iterable<string, array{0: string}> */
    public static function kinds(): iterable
    {
        foreach (array_keys(self::STORED) as $kind) {
            yield $kind => [$kind];
        }
    }

    #[DataProvider('kinds')]
    public function testAStyleMarksEachTrackWhoseStoredValueOrLabelAnswersItsCondition(string $kind): void
    {
        $wrong = [];
        foreach (self::OPERATORS as $operator) {
            foreach (self::ASKED[$kind] as $value) {
                $table = $this->preview->page([['key' => 'file.filename'], ['key' => $kind . '.format']], self::style($kind, $operator, $value), [], 500, true);
                self::assertTrue($table->isSuccess(), $table->getMessage());
                foreach ($table->getValue()->rows as $row) {
                    $tracks = $this->tracks[$kind][$row['id']] ?? [];
                    if ($tracks === []) {
                        continue;
                    }
                    $drawn = self::styledParts($row['cells'][1]);
                    $expected = array_map(static fn(array $track): bool => self::answers($kind, $operator, $value, $track), $tracks);
                    if ($drawn !== $expected) {
                        $wrong[] = sprintf('%s %s "%s" on %s: drew %s, expected %s', $kind, $operator, $value, json_encode($tracks), json_encode($drawn), json_encode($expected));
                    }
                }
            }
        }

        self::assertSame([], array_slice($wrong, 0, 25), count($wrong) . ' track cells were marked differently from their stored value and label.');
    }

    /** With the stored values shown, a style that names a label still marks the tracks that show it. */
    #[DataProvider('kinds')]
    public function testWithLabelsOffAStyleMarksTheSameTracks(string $kind): void
    {
        $logger = new SpyLogger();
        $runners = new SqliteRunnerFactory();
        $enrichment = new MediaRowEnrichmentRepository($this->library, $logger, $runners);
        $resolver = new MediaRowColumnResolver(new SystemMonotonicClock(), $logger, new ResultHandler($logger), $enrichment, new MediaManagerLookupRepository($this->library, $logger, $runners), new FilterConditionBuilder());
        $key = $kind . '.format';
        $rows = $resolver->resolveMultiTrackColumns(array_map(static fn(int $id): MediaTableRow => MediaTableRow::fromRow(['id' => $id]), array_keys($this->tracks[$kind])), [$key], false);
        $metadata = MediaColumnReferenceCatalog::columns();
        $factory = new PresetPreviewFactory();

        $wrong = [];
        foreach (self::OPERATORS as $operator) {
            foreach (self::ASKED[$kind] as $value) {
                $presenter = $factory->presenter($factory->evaluator(self::style($kind, $operator, $value)));
                foreach ($rows as $row) {
                    $tracks = $this->tracks[$kind][$row->id];
                    $shown = Cast::toString($row->extra[Cast::toString($metadata[$key]['row_key'] ?? '')] ?? '');
                    self::assertSame(implode(' | ', array_column($tracks, 0)), $shown, 'The stored values were not shown with the labels off.');
                    $drawn = self::styledParts($presenter->renderCellFromMetadata($key, $row->toArray(), $metadata, [$key => ['key' => $key]]));
                    $expected = array_map(static fn(array $track): bool => self::answers($kind, $operator, $value, $track), $tracks);
                    if ($drawn !== $expected) {
                        $wrong[] = sprintf('%s %s "%s" on %s: drew %s, expected %s', $kind, $operator, $value, json_encode($tracks), json_encode($drawn), json_encode($expected));
                    }
                }
            }
        }

        self::assertSame([], array_slice($wrong, 0, 25), count($wrong) . ' track cells were marked differently with the labels off.');
    }

    #[DataProvider('kinds')]
    public function testAFilterFindsTheFilesWhoseTracksAnswerItsCondition(string $kind): void
    {
        $wrong = [];
        foreach (self::OPERATORS as $operator) {
            foreach (self::ASKED[$kind] as $value) {
                $found = $this->preview->matches(['rules' => [['source' => $kind, 'field' => 'format', 'operator' => $operator, 'values' => [$value], 'enabled' => true]]]);
                self::assertTrue($found->isSuccess(), $found->getMessage());
                $ids = $found->getValue();
                sort($ids);
                $positive = FilterValueConditions::positiveOperator($operator);
                $expected = [];
                foreach ($this->tracks[$kind] as $fileId => $tracks) {
                    $any = array_any($tracks, static fn(array $track): bool => self::answers($kind, $positive, $value, $track));
                    if ($any !== FilterValueConditions::isNegativeOperator($operator)) {
                        $expected[] = $fileId;
                    }
                }
                // A file with no track of this kind has none that answers, which a negative rule
                // finds and the slow answer leaves out.
                $ids = array_values(array_intersect($ids, array_keys($this->tracks[$kind])));
                sort($expected);
                if ($ids !== $expected) {
                    $wrong[] = sprintf('%s %s "%s": found %s, expected %s', $kind, $operator, $value, json_encode($ids), json_encode($expected));
                }
            }
        }

        self::assertSame([], $wrong, 'A filter on a format found other files than the tracks\' stored values and labels answer.');
    }

    /**
     * The slow answer: whether one track answers the condition, read on its stored value and on its
     * label, either for a positive operator and both for a negative one.
     *
     * @param array{0: string, 1: string|null} $track
     */
    private static function answers(string $kind, string $operator, string $value, array $track): bool
    {
        [$format, $profile] = $track;
        $label = MediaInfoDisplayLabels::label($kind, $format, $profile) ?? $format;
        $positive = FilterValueConditions::positiveOperator($operator);
        $meta = FilterValueConditions::resolveFilterFieldMeta($kind, 'format');
        $either = FilterValueMatch::matches($positive, [$value], $format, $meta) || FilterValueMatch::matches($positive, [$value], $label, $meta);

        return FilterValueConditions::isNegativeOperator($operator) ? !$either : $either;
    }

    /** @return array<string, mixed> One style that marks a format cell meeting the condition. */
    private static function style(string $kind, string $operator, string $value): array
    {
        return ['version' => 2, 'styles' => [[
            'id' => 'probe', 'enabled' => true, 'columns' => [['source' => $kind, 'field' => 'format']],
            'operator' => $operator, 'values' => [$value],
            'decoration' => ['icon' => '', 'iconColor' => '', 'borderColor' => '', 'textColor' => 'style-red'], 'when' => [],
        ]]];
    }

    /** @return list<bool> Whether each track's part of a cell is drawn by the style. */
    private static function styledParts(string $cell): array
    {
        $parts = preg_split('~ <span class="mv-sep" aria-hidden="true">\|</span> | \| ~', $cell);
        self::assertIsArray($parts);

        return array_map(PresetPreview::isStyled(...), $parts);
    }
}
