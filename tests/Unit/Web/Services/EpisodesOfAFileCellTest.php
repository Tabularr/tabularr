<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaTable\Fields\EpisodeOrdinal;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\Web\Models\MediaTableRow;
use App\Web\Presenters\MediaRowPresenter;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\MediaRowColumnResolver;
use PHPUnit\Framework\TestCase;
use Tests\Support\Database\IdentityLibrary;

/**
 * Season / Disc + Episode / Track names every episode its file holds, while the number the row
 * carries, by which the column sorts and filters, stays the first episode's. The episodes of all the
 * rows of a page come from one read, and only where the column is shown.
 */
final class EpisodesOfAFileCellTest extends TestCase
{
    private const string COLUMN = 'entry.' . EpisodeOrdinal::FIELD;

    private IdentityLibrary $library;

    protected function setUp(): void
    {
        $this->library = IdentityLibrary::build(self::createStub(LoggerInterface::class));
    }

    protected function tearDown(): void
    {
        $this->library->db->close();
    }

    public function testACellNamesEveryEpisodeOfItsFile(): void
    {
        $cells = $this->cells('x_plain', [
            'Show - S01E01 - 1080p.mkv', 'Show - S01E02-E03 - 1080p.mkv', 'Show - S01E02-E03 - 1080p.en.srt',
            'Show - S01E04E06.mkv', 'Show - S01E24-S02E01.mkv',
        ]);

        self::assertSame([
            'Show - S01E01 - 1080p.mkv'        => '1 x 1',
            'Show - S01E02-E03 - 1080p.mkv'    => '1 x 2-3',
            'Show - S01E02-E03 - 1080p.en.srt' => '1 x 2-3',
            'Show - S01E04E06.mkv'             => '1 x 4, 6',
            'Show - S01E24-S02E01.mkv'         => '1 x 24, 2 x 1',
        ], $cells);
        self::assertSame(
            ['Show - S01E02-E03 - 1080p.mkv' => 'S01E02-E03', 'Show - S01E04E06.mkv' => 'S01E04, E06'],
            $this->cells('standard', ['Show - S01E02-E03 - 1080p.mkv', 'Show - S01E04E06.mkv']),
        );
    }

    public function testTheEpisodesOfAPageAreOneReadAndNoneWhereTheColumnIsNotShown(): void
    {
        $rows = array_map($this->row(...), array_keys($this->library->files));
        self::assertGreaterThan(40, count($rows));

        [, $shown] = $this->library->db->countingStatements(fn(): array => $this->resolver()->resolveFileColumnLookups($rows, [self::COLUMN], static fn(): array => []));
        [, $hidden] = $this->library->db->countingStatements(fn(): array => $this->resolver()->resolveFileColumnLookups($rows, ['file.filename'], static fn(): array => []));

        self::assertSame([1], array_values($shown));
        self::assertSame([], $hidden);
    }

    public function testTheNumberTheRowSortsAndFiltersByStaysTheFirstEpisodes(): void
    {
        $row = $this->row('Show - S01E04E06.mkv');
        $this->resolver()->resolveFileColumnLookups([$row], [self::COLUMN], static fn(): array => []);

        self::assertSame(1004, $row->extra['col_entry_' . EpisodeOrdinal::FIELD]);
        self::assertSame([[1, 4], [1, 6]], $row->extra['col_entry_' . EpisodeOrdinal::FIELD . EpisodeOrdinal::EPISODES]);
    }

    /**
     * @param list<string> $names
     * @return array<string, string> the text of each file's cell
     */
    private function cells(string $format, array $names): array
    {
        $rows = $this->resolver()->resolveFileColumnLookups(array_map($this->row(...), $names), [self::COLUMN], static fn(): array => []);
        $presenter = new MediaRowPresenter([], null, null, new LanguageUtils(), new ByteFormatter(), null, false);
        $cells = [];
        foreach ($rows as $row) {
            $html = $presenter->renderCellFromMetadata(self::COLUMN, $row->toArray(), MediaColumnReferenceCatalog::columns(), [self::COLUMN => ['format' => $format]]);
            $cells[$row->filename] = trim(strip_tags($html));
        }

        return $cells;
    }

    private function row(string $name): MediaTableRow
    {
        $id = $this->library->files[$name];
        $number = $this->library->db->querySingle(
            'SELECT ' . EpisodeOrdinal::sql('mvo.number', 'me.number') . ' FROM media_files mf'
            . ' JOIN media_entry_items mei ON mei.media_item_id = mf.media_item_id AND mei.position = 1'
            . ' JOIN media_entries me ON me.id = mei.media_entry_id JOIN media_volumes mvo ON mvo.id = me.media_volume_id WHERE mf.id = ' . $id,
        );

        return MediaTableRow::fromRow(['id' => $id, 'filename' => $name, 'col_entry_' . EpisodeOrdinal::FIELD => $number]);
    }

    private function resolver(): MediaRowColumnResolver
    {
        $logger = self::createStub(LoggerInterface::class);
        $runners = new SqliteRunnerFactory();

        return new MediaRowColumnResolver(
            new SystemMonotonicClock(),
            $logger,
            new ResultHandler($logger),
            new MediaRowEnrichmentRepository($this->library->database, $logger, $runners),
            self::createStub(MediaManagerLookupRepository::class),
            new FilterConditionBuilder(),
        );
    }
}
