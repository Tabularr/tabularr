<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Query;

use App\Config\Model\MediaKind;
use App\Core\Database\BuiltQuery;
use App\Core\Utils\RowCast;
use App\Web\Config\GeneralSearchTypeCatalog;
use App\Web\Query\GeneralSearchNames;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Web\SearchDatabaseTest;

/** Pins which files a typed query finds by their names, in the first part and the walk together, and which it leaves out. */
final class GeneralSearchFileBranchDatabaseTest extends SearchDatabaseTest
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->insert('libraries', ['id' => 1, 'name' => 'Movies', 'kind' => 'library']);
        $this->insert('libraries', ['id' => 2, 'name' => 'Work', 'kind' => 'work_folder']);
        $this->title(1, 'The Wire', ['kind' => 'series', 'release_year' => 2002, 'tvdb_id' => 603], 'The.Wire.S01E05.2160p.x265-FLUX.mkv');
        $this->title(2, 'Heat', ['release_year' => 1995], 'Heat (1995) 1080p.mkv');
        $this->title(3, 'Album', ['kind' => 'album', 'artist' => 'Band'], '05 - Café_100%.mp3');
        $this->title(4, 'Tokyo', [], '東京物語 1953.mkv');
        $this->title(5, 'Broken', [], "Bad\xE9Name 603.mkv");
        $this->title(6, 'Removed', [], 'Removed FLUX 603.mkv');
        $this->db->exec("UPDATE media_files SET deleted_at = '2026-11-01 00:00:00' WHERE id = 6");
        $this->title(7, 'Working', [], 'Working FLUX 603.mkv');
        $this->db->exec('UPDATE media_files SET library_id = 2 WHERE id = 7');
        $this->title(8, 'Library', [], 'Library FLUX.mkv');
        $this->title(9, 'Identified', [], 'aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa.mkv');
        $this->title(10, 'Amelie', [], "Ame\u{301}lie decomposed.mkv");
        $this->title(11, 'Amelie', [], 'Plain Amelie.mkv');
        $this->title(12, 'Moscow', [], 'В Москва 80.mkv');
        $this->title(13, 'Greece', [], 'Η ΕΛΛΆΔΑ 80.mkv');
        $this->title(14, 'Wide', [], '全角 ａｂｃ 80.mkv');
        $this->title(15, 'Blade', [], 'Blade.Runner.2049.2017.mkv');
        $this->title(16, 'Blade', [], 'Blade Runner 2049 (2017).mkv');
        $this->title(17, 'Blade', [], 'Blade_Runner_2049_5.1-GRP.mkv');
        $this->title(18, 'Spider', [], 'Spider-Man Homecoming (2017) [DTS-HD MA 5.1].mkv');
        $this->title(19, 'Glob', [], 'Glob [x]*? 531 5x1.mkv');
        $this->db->exec('UPDATE media_files SET library_id = 1 WHERE id = 8');
    }

    /** @param list<int> $expected */
    #[DataProvider('searches')]
    public function testFilesAreFoundByAnyPartOfTheirNames(string $term, array $expected): void
    {
        $found = $this->files($term);
        sort($found);
        self::assertSame($expected, $found);
    }

    /** @return iterable<string, array{string, list<int>}> */
    public static function searches(): iterable
    {
        yield 'a resolution' => ['2160p', [1]];
        yield 'an episode number' => ['S01E05', [1]];
        yield 'the end of an episode number, in another case' => ['e05', [1]];
        yield 'a number inside a word' => ['265', [1]];
        yield 'a word after a dot' => ['wire', [1]];
        yield 'a release group, with a removed and a work folder file left out' => ['FLUX', [1, 8]];
        yield 'a number that is another title\'s id' => ['603', [5]];
        yield 'one letter finds the start of a name' => ['t', [1]];
        yield 'one letter inside a name' => ['w', []];
        yield 'two digits find the start of a name' => ['05', [3]];
        yield 'two short words find the start of a name' => ['b r', []];
        yield 'a short word beside a longer one matches anywhere' => ['05 100', [3]];
        yield 'three digits match anywhere' => ['049', [15, 16, 17]];
        yield 'every term has to be in the name' => ['wire flux', [1]];
        yield 'a term the name lacks' => ['wire heat', []];
        yield 'a year beside a word' => ['heat 1995', [2]];
        yield 'a year on its own' => ['1995', [2]];
        yield 'a year the name lacks' => ['wire 2002', []];
        yield 'two ideographs at the start' => ['東京', [4]];
        yield 'two ideographs inside a name' => ['物語', [4]];
        yield 'an accent in another case' => ['CAFÉ', [3]];
        yield 'an accent typed finds it decomposed and left out' => ['amélie', [10, 11]];
        yield 'an accent left out finds the plain name alone' => ['amelie', [11]];
        yield 'a plain word does not reach an accent' => ['Cafe', []];
        yield 'Cyrillic in lower case' => ['москва', [12]];
        yield 'Cyrillic in upper case' => ['МОСКВА', [12]];
        yield 'Greek in lower case' => ['ελλάδα', [13]];
        yield 'full width letters in upper case' => ['ＡＢＣ', [14]];
        yield 'spaces typed find every separator' => ['blade runner 2049', [15, 16, 17]];
        yield 'dots typed find every separator' => ['Blade.Runner.2049', [15, 16, 17]];
        yield 'underscores typed find every separator' => ['blade_runner', [15, 16, 17]];
        yield 'a dash typed finds every separator' => ['runner-2049', [15, 16, 17]];
        yield 'a decimal point is no wildcard' => ['5.1', [17, 18]];
        yield 'separators typed mixed find the name with others mixed' => ['dts-hd.ma', [18]];
        yield 'dots typed find a dash and a space' => ['spider.man.homecoming', [18]];
        yield 'a separator between letters and digits' => ['ma_5-1', [18]];
        yield 'brackets, a star, and a question mark are literal' => ['[x]*?', [19]];
        yield 'a star is no wildcard' => ['gl*b', []];
        yield 'a question mark is no wildcard' => ['5?1', []];
        yield 'a percent sign is literal' => ['100%', [3]];
        yield 'a percent sign is no wildcard' => ['1%0', []];
        yield 'an underscore alone is literal' => ['_', []];
        yield 'a name that is not UTF-8' => ['Bad', [5]];
        yield 'the bytes of a name that is not UTF-8' => ["d\xE9N", [5]];
        yield 'a word pasted two thousand times' => [str_repeat('flux ', 2000), [1, 8]];
        yield 'a word typed again in another case' => ['flux wire FLUX Wire', [1]];
        yield 'an id operator narrows to its title' => ['tvdb:603 s01e05', [1]];
        yield 'an id operator with a word the title\'s files lack' => ['tvdb:603 heat', []];
        yield 'an id operator alone names the title' => ['tvdb:603', []];
        yield 'a MusicBrainz id names no file' => ['aaaaaaaa-1111-4111-8111-aaaaaaaaaaaa', []];
        yield 'blank' => ['  ', []];
        yield 'sql stays text' => ["x' OR 1=1 --", []];
    }

    /** The names that start with the query lead, and the rest follow in name order. */
    public function testNamesThatStartWithTheQueryLeadInNameOrder(): void
    {
        $this->title(20, 'A', [], 'a flux.mkv');
        $this->title(21, 'B', [], 'FLUX two.mkv');
        $this->title(22, 'C', [], 'flux one.mkv');
        $this->title(23, 'D', [], 'flux');

        self::assertSame([23, 22, 21, 20, 8, 1], $this->files('flux'));
        self::assertSame([23, 22], $this->firstPart('flux', 2));
        self::assertSame([23, 22, 21], $this->firstPart('flux', 100), 'The first part holds the names that start with it alone.');
    }

    public function testAFileCarriesItsTitleAndItsPath(): void
    {
        $hit = $this->searchRepository()->search('The.Wire', [GeneralSearchTypeCatalog::FILE], 10)->getValue()['items'][0];

        self::assertSame(
            ['file', 1, 1, 'The Wire', '/library/1', 2002, MediaKind::Series, 1, '/library/1/file.mkv'],
            [$hit->entityType, $hit->entityId, $hit->mediaTitleId, $hit->parentTitle, $hit->titlePath, $hit->releaseYear,
                $hit->titleKind, $hit->libraryFileId, $hit->libraryFilePath],
        );
    }

    public function testFilesShareThePageWithTheOtherTypes(): void
    {
        self::assertSame(
            ['movie:2', 'file:2'],
            self::keys($this->searchRepository()->search('heat', GeneralSearchTypeCatalog::all(), 10)->getValue()['items']),
        );
    }

    public function testFilesAreLeftOutWhileTheirTypeIsOff(): void
    {
        $types = array_values(array_diff(GeneralSearchTypeCatalog::all(), [GeneralSearchTypeCatalog::FILE]));
        $repository = $this->searchRepository();

        self::assertSame([], $repository->search('The.Wire.S01', $types, 10)->getValue()['items']);
        self::assertSame([], $repository->searchFiles('2160p', $types, 10, [])->getValue()['items']);
    }

    /** The first part seeks in the filename index, so the titles wait for no walk of it. */
    public function testTheFirstPartSeeksInTheFilenameIndex(): void
    {
        $query = GeneralSearchNames::filesStarting('flux', 10);
        $plan = array_map(
            static fn(array $row): string => RowCast::string($row['detail']),
            $this->rows(new BuiltQuery('EXPLAIN QUERY PLAN ' . $query->sql, $query->bindings)),
        );

        self::assertCount(1, $plan, implode("\n", $plan));
        self::assertMatchesRegularExpression('/^SEARCH mf USING .*idx_media_files_sort_filename \(filename>\? AND filename<\?\)/', $plan[0]);
    }

    /**
     * The first part's files, then the walk's.
     *
     * @return list<int>
     */
    private function files(string $term): array
    {
        $first = $this->firstPart($term, 100);
        $walk = $this->searchRepository()->searchFiles($term, [GeneralSearchTypeCatalog::FILE], 100, $first);
        self::assertTrue($walk->isSuccess(), $walk->getMessage());
        self::assertTrue($walk->getValue()['complete']);

        return [...$first, ...array_column($walk->getValue()['items'], 'entityId')];
    }

    /** @return list<int> */
    private function firstPart(string $term, int $limit): array
    {
        $found = $this->searchRepository()->search($term, [GeneralSearchTypeCatalog::FILE], $limit);
        self::assertTrue($found->isSuccess(), $found->getMessage());

        return array_column($found->getValue()['items'], 'entityId');
    }
}
