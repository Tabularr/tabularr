<?php

declare(strict_types=1);

namespace Tests\Unit\Web\ValueCatalogs;

use App\Core\Utils\LanguageUtils;
use App\Web\ValueCatalogs\CatalogEntry;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;

final class LanguageCatalogTest extends TestCase
{
    private LanguageCatalog $catalog;

    protected function setUp(): void
    {
        $this->catalog = new LanguageCatalog(new LanguageUtils());
    }

    public function testEntriesAreBaseCodesThenSpecialCodesThenRegionalTags(): void
    {
        $entries = $this->catalog->entries();
        $values = self::values($entries);
        $base = count((new LanguageUtils())->getIso2ToNameMap());

        self::assertSame('af', $values[0]);
        self::assertSame(['enm', 'und', 'mul', 'zxx'], array_slice($values, $base, 4));
        self::assertSame('Middle English', $entries[$base]->label, 'enm is named Middle English, so its chip never reads as a bare code');
        self::assertSame('en-US', $values[$base + 4]);
        self::assertContains('zh-Hant', $values, 'a regional name override is offered too');
        self::assertSame(count($values), count(array_unique(array_map(strtolower(...), $values))), 'no value is offered twice');
        foreach (array_slice($values, 0, $base) as $value) {
            self::assertMatchesRegularExpression('/^[a-z]{2}$/', $value);
        }
    }

    public function testTheCommonRegionalTagsAreTheCuratedListAlone(): void
    {
        self::assertSame((new LanguageUtils())->getCommonRegionalTags(), self::values($this->catalog->commonRegionalTags()));
        self::assertNotContains('zh-Hant', self::values($this->catalog->commonRegionalTags()));
    }

    public function testLabelsComeFromTheLanguageMapUnchanged(): void
    {
        $byValue = [];
        foreach ($this->catalog->entries() as $entry) {
            $byValue[$entry->value] = $entry;
        }

        self::assertSame('English', $byValue['en']->label);
        self::assertSame('Undetermined', $byValue['und']->label);
        self::assertSame('No linguistic content', $byValue['zxx']->label);
        self::assertSame('English', $byValue['en-US']->label);
        self::assertSame('Portuguese (Brazil)', $byValue['pt-BR']->label);
    }

    public function testAliasesFindALanguageAndNeverRepeatItsLabelOrCode(): void
    {
        $german = $this->find($this->catalog->baseLanguages(), 'de');

        self::assertSame(['deu', 'ger'], $german->aliases);
        self::assertSame(['eng'], $this->find($this->catalog->baseLanguages(), 'en')->aliases);
        self::assertContains('pt-br', $this->find($this->catalog->baseLanguages(), 'pt')->aliases);
    }

    public function testBaseLanguagesByNameAreSortedByName(): void
    {
        $labels = array_map(static fn(CatalogEntry $entry): string => $entry->label, $this->catalog->baseLanguagesByName());
        $sorted = $labels;
        natcasesort($sorted);

        self::assertSame(array_values($sorted), $labels);
        self::assertCount(count($this->catalog->baseLanguages()), $labels);
    }

    /**
     * @param list<CatalogEntry> $entries
     * @return list<string>
     */
    private static function values(array $entries): array
    {
        return array_map(static fn(CatalogEntry $entry): string => $entry->value, $entries);
    }

    /** @param list<CatalogEntry> $entries */
    private function find(array $entries, string $value): CatalogEntry
    {
        foreach ($entries as $entry) {
            if ($entry->value === $value) {
                return $entry;
            }
        }
        self::fail("No entry $value.");
    }
}
