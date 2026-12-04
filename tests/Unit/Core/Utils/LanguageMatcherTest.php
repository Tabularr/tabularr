<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageMatcher;
use App\Core\Utils\LanguageUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LanguageMatcherTest extends TestCase
{
    /**
     * Track tags in the order of the expectation strings below. `null` is a track with no
     * tag. `yue` is a Chinese alias in the map, and `tlh` is a code the map lacks.
     */
    private const array TAGS = [
        'en', 'eng', 'en-US', 'en-GB', 'English', 'enm', 'EN-us', 'en_US', 'en-US-POSIX',
        'pt', 'pt-BR', 'por', 'zh', 'yue', 'tlh', 'tlh-Latn', 'tlhx', 'und', '', null,
    ];

    /**
     * One character per tag of {@see TAGS}: `x` matches, `.` does not.
     *
     * @return iterable<string, array{0: list<string>, 1: string}>
     */
    public static function selectionProvider(): iterable
    {
        // English tags first, then en-US-POSIX, then the rest of TAGS.
        yield 'en covers every English tag'     => [['en'],      'xxxxx.xx' . 'x' . '...........'];
        yield 'eng is the same language as en'  => [['eng'],     'xxxxx.xx' . 'x' . '...........'];
        yield 'a name selects its language'     => [['English'], 'xxxxx.xx' . 'x' . '...........'];
        yield 'en-US matches only itself'       => [['en-US'],   '..x...xx' . '.' . '...........'];
        yield 'an uppercase region is the same' => [['EN-US'],   '..x...xx' . '.' . '...........'];
        yield 'an underscore reads as a hyphen' => [['en_us'],   '..x...xx' . '.' . '...........'];
        yield 'pt covers pt-BR and por'         => [['pt'],      '........' . '.' . 'xxx........'];
        yield 'pt-BR matches only itself'       => [['pt-BR'],   '........' . '.' . '.x.........'];
        yield 'zh covers the yue alias'         => [['zh'],      '........' . '.' . '...xx......'];
        yield 'two known codes are both kept'   => [['pt', 'zh'], '........' . '.' . 'xxxxx......'];
        yield 'an unknown base covers regions'  => [['tlh'],     '........' . '.' . '.....xx....'];
        yield 'an unknown base is a whole code' => [['TLH'],     '........' . '.' . '.....xx....'];
        yield 'und selects untagged tracks'     => [['und'],     '........' . '.' . '........xxx'];
        yield 'several codes are any of them'   => [['', 'pt-BR', 'und', 'en-GB'], '...x....' . '.' . '.x......xxx'];
        yield 'blank codes are dropped'         => [['', ' '],   '........' . '.' . '...........'];
        yield 'an empty selection is nothing'   => [[],          '........' . '.' . '...........'];
    }

    /** @param list<string> $selection */
    #[DataProvider('selectionProvider')]
    public function testMatchesAnswersEachTrackTag(array $selection, string $expected): void
    {
        $matcher = new LanguageMatcher(new LanguageUtils());

        $actual = '';
        foreach (self::TAGS as $tag) {
            $actual .= $matcher->matches($tag, $selection) ? 'x' : '.';
        }

        $this->assertSame($expected, $actual, 'Tags: ' . implode(' ', array_map(static fn(?string $t): string => $t ?? 'null', self::TAGS)));
    }

    /**
     * The SQL form, run over rows whose normalized column is what the MediaInfo parsers
     * write, selects exactly the rows `matches()` accepts.
     *
     * @param list<string> $selection
     */
    #[DataProvider('selectionProvider')]
    public function testSqlConditionAgreesWithMatchesRowForRow(array $selection, string $expected): void
    {
        $languages = new LanguageUtils();
        $matcher = new LanguageMatcher($languages);
        $db = new \SQLite3(':memory:');
        $db->exec('CREATE TABLE tracks (id INTEGER PRIMARY KEY, language TEXT, language_normalized TEXT)');
        $insert = $db->prepare('INSERT INTO tracks (id, language, language_normalized) VALUES (:id, :language, :normalized)');
        $this->assertNotFalse($insert);
        foreach (self::TAGS as $index => $tag) {
            $insert->bindValue(':id', $index, SQLITE3_INTEGER);
            $insert->bindValue(':language', $tag, $tag === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $normalized = $languages->normalizeToIso2($tag);
            $insert->bindValue(':normalized', $normalized, $normalized === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->execute();
            $insert->reset();
        }

        $condition = $matcher->sqlCondition('t.language', 't.language_normalized', $selection, new SqlPlaceholderAllocator());
        $select = $db->prepare('SELECT id FROM tracks t WHERE ' . $condition->sql . ' ORDER BY id');
        $this->assertNotFalse($select, $db->lastErrorMsg());
        foreach ($condition->bindings as $name => [$value, $type]) {
            $select->bindValue($name, $value, $type);
        }
        $rows = $select->execute();
        $this->assertNotFalse($rows);
        $matchedIds = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $matchedIds[] = Cast::toInt($row['id']);
        }

        $actual = '';
        foreach (array_keys(self::TAGS) as $index) {
            $actual .= in_array($index, $matchedIds, true) ? 'x' : '.';
        }
        $this->assertSame($expected, $actual, $condition->sql);
        $db->close();
    }

    public function testSqlConditionBindsEveryValueAndInterpolatesOnlyTheColumns(): void
    {
        $matcher = new LanguageMatcher(new LanguageUtils());

        $condition = $matcher->sqlCondition('mt.language', 'mt.language_normalized', ['en', "x'); DROP TABLE t; --"], new SqlPlaceholderAllocator());

        $this->assertStringNotContainsString('DROP', $condition->sql);
        $this->assertSame(['EN', "x'); drop table t; --", "x'); drop table t; ---"], array_column($condition->bindings, 0));
    }

    public function testCodesNamingOneLanguageBindOnce(): void
    {
        $matcher = new LanguageMatcher(new LanguageUtils());

        $condition = $matcher->sqlCondition('mt.language', 'mt.language_normalized', ['en', 'eng', 'English', 'en-US', 'EN-us'], new SqlPlaceholderAllocator());

        $this->assertSame(['EN', 'en-us'], array_column($condition->bindings, 0));
        $this->assertSame("(mt.language_normalized = :v1 OR REPLACE(LOWER(TRIM(mt.language)), '_', '-') = :v2)", $condition->sql);
    }

    public function testAnEmptySelectionIsAFalseCondition(): void
    {
        $matcher = new LanguageMatcher(new LanguageUtils());

        $condition = $matcher->sqlCondition('mt.language', 'mt.language_normalized', [' '], new SqlPlaceholderAllocator());

        $this->assertSame('1 = 0', $condition->sql);
        $this->assertSame([], $condition->bindings);
    }
}
