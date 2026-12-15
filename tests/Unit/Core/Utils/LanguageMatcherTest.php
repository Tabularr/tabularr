<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Utils;

use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Utils\Cast;
use App\Core\Utils\Json;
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

    /**
     * Every way a language is written that the filter of the language finds, and the ones it does
     * not: Norwegian holds Bokmål and Nynorsk while each of them holds itself alone, and a regional
     * tag holds the codes that Tabularr reads as it.
     *
     * @return iterable<string, array{0: list<string>, 1: list<string>, 2: list<string>}>
     */
    public static function writtenFormProvider(): iterable
    {
        $norwegian = ['no', 'nor', 'Norwegian', 'no-NO', 'nb', 'nob', 'nb-NO', 'Norwegian Bokmål', 'nn', 'nno', 'nn-NO', 'Norwegian Nynorsk'];
        yield 'no finds each written form'    => [['no'], $norwegian, ['sv', 'da', 'en', 'und', '']];
        yield 'nor is the same language'      => [['nor'], $norwegian, ['sv']];
        yield 'nb finds Bokmål alone'         => [['nb'], ['nb', 'nob', 'nb-NO', 'Norwegian Bokmål'], ['no', 'nor', 'no-NO', 'nn', 'nno']];
        yield 'nn finds Nynorsk alone'        => [['nn'], ['nn', 'nno', 'nn-NO', 'Norwegian Nynorsk'], ['no', 'nor', 'no-NO', 'nb', 'nob']];
        yield 'no-NO finds itself alone'      => [['no-NO'], ['no-NO', 'no_no'], ['no', 'nb', 'nb-NO', 'nn']];
        yield 'pt-BR finds pob'               => [['pt-BR'], ['pt-BR', 'pt_br', 'pob', 'POB'], ['pt', 'por', 'pt-PT', 'es']];
        yield 'pt finds every Portuguese tag' => [['pt'], ['pt', 'por', 'pt-BR', 'pob', 'pt-PT'], ['es']];
        yield 'zh-TW finds zhtw'              => [['zh-TW'], ['zh-TW', 'zh_tw', 'zhtw'], ['zh', 'chi', 'zh-CN', 'yue', 'cmn']];
        yield 'is finds both Icelandic codes' => [['is'], ['is', 'isl', 'ice', 'ICE', 'is-IS', 'Icelandic'], ['no', 'da', 'und']];
        yield 'ice is the same language'      => [['ice'], ['is', 'isl', 'ice'], ['no']];
        yield 'zh finds every Chinese tag'    => [['zh'], ['zh', 'chi', 'zho', 'zh-TW', 'zhtw', 'yue', 'cmn'], ['ja']];
    }

    /**
     * @param list<string> $selection
     * @param list<string> $found
     * @param list<string> $missed
     */
    #[DataProvider('writtenFormProvider')]
    public function testASelectionFindsEveryWayItsLanguageIsWritten(array $selection, array $found, array $missed): void
    {
        $matcher = new LanguageMatcher(new LanguageUtils());
        $tags = [...$found, ...$missed];

        self::assertSame($found, array_values(array_filter($tags, static fn(string $tag): bool => $matcher->matches($tag, $selection))));
        self::assertSame($found, self::tagsTheSqlFinds($tags, $selection));
    }

    /**
     * A track read before Tabularr knew the code `ice` has no normalized language on record, and
     * the SQL form finds it by the tag itself, so a filter needs no new read of the files.
     */
    public function testATrackTaggedIceIsFoundBeforeItsFileIsReadAgain(): void
    {
        $db = new \SQLite3(':memory:');
        $db->exec("CREATE TABLE tracks (id INTEGER PRIMARY KEY, language TEXT, language_normalized TEXT);
            INSERT INTO tracks (language, language_normalized) VALUES ('ice', NULL), ('is', 'IS'), ('en', 'EN')");
        $condition = (new LanguageMatcher(new LanguageUtils()))->sqlCondition('t.language', 't.language_normalized', ['is'], new SqlPlaceholderAllocator());
        $select = $db->prepare('SELECT group_concat(language) AS found FROM tracks t WHERE ' . $condition->sql);
        self::assertNotFalse($select);
        foreach ($condition->bindings as $name => [$value, $type]) {
            $select->bindValue($name, $value, $type);
        }
        $rows = $select->execute();
        self::assertNotFalse($rows);

        self::assertSame(['found' => 'ice,is'], $rows->fetchArray(SQLITE3_ASSOC));
    }

    /** The two forms agree for each language of the code table, as a track's tag and as a selection. */
    public function testSqlConditionAgreesWithMatchesForEveryRowOfTheLanguageCodeTable(): void
    {
        $text = file_get_contents(dirname(__DIR__, 3) . '/Fixtures/language-code-table.json');
        self::assertNotFalse($text);
        $tags = array_map(strval(...), array_keys(Json::decodeObjectOrEmpty($text)));
        self::assertGreaterThanOrEqual(15, count($tags));
        $matcher = new LanguageMatcher(new LanguageUtils());

        foreach ($tags as $selected) {
            self::assertSame(
                array_values(array_filter($tags, static fn(string $tag): bool => $matcher->matches($tag, [$selected]))),
                self::tagsTheSqlFinds($tags, [$selected]),
                'The two forms disagree on a selection of "' . $selected . '".',
            );
        }
    }

    /**
     * The tags whose rows the SQL form selects, with each normalized column as the MediaInfo
     * parsers write it.
     *
     * @param list<string> $tags
     * @param list<string> $selection
     * @return list<string>
     */
    private static function tagsTheSqlFinds(array $tags, array $selection): array
    {
        $languages = new LanguageUtils();
        $db = new \SQLite3(':memory:');
        $db->exec('CREATE TABLE tracks (id INTEGER PRIMARY KEY, language TEXT, language_normalized TEXT)');
        $insert = $db->prepare('INSERT INTO tracks (id, language, language_normalized) VALUES (:id, :language, :normalized)');
        self::assertNotFalse($insert);
        foreach ($tags as $index => $tag) {
            $normalized = $languages->normalizeToIso2($tag);
            $insert->bindValue(':id', $index, SQLITE3_INTEGER);
            $insert->bindValue(':language', $tag, SQLITE3_TEXT);
            $insert->bindValue(':normalized', $normalized, $normalized === null ? SQLITE3_NULL : SQLITE3_TEXT);
            $insert->execute();
            $insert->reset();
        }
        $condition = (new LanguageMatcher($languages))->sqlCondition('t.language', 't.language_normalized', $selection, new SqlPlaceholderAllocator());
        $select = $db->prepare('SELECT id FROM tracks t WHERE ' . $condition->sql . ' ORDER BY id');
        self::assertNotFalse($select, $db->lastErrorMsg());
        foreach ($condition->bindings as $name => [$value, $type]) {
            $select->bindValue($name, $value, $type);
        }
        $rows = $select->execute();
        self::assertNotFalse($rows);
        $found = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $found[] = $tags[Cast::toInt($row['id'])];
        }
        $db->close();

        return $found;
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
