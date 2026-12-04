<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Core\Models\Result;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Tasks\TrackEdit\StreamKind;
use App\Web\Repositories\TrackValueCountRepository;
use App\Web\Services\TrackEditor\TrackPresetSuggestions;
use App\Web\ValueCatalogs\LanguageCatalog;
use PHPUnit\Framework\TestCase;

final class TrackPresetSuggestionsTest extends TestCase
{
    public function testLanguageNamesAreKeyedByLowercaseCodeAndSortedByName(): void
    {
        $names = $this->suggestions(self::createStub(TrackValueCountRepository::class))->languageNames();

        self::assertSame('English', $names['en']);
        self::assertSame('Tagalog', $names['tl']);
        $sorted = array_values($names);
        natcasesort($sorted);
        self::assertSame(array_values($sorted), array_values($names));
    }

    public function testLanguageEntriesAreTheBaseLanguagesByNameWithTheirAliases(): void
    {
        $entries = $this->suggestions(self::createStub(TrackValueCountRepository::class))->languageEntries();

        $german = array_values(array_filter($entries, static fn(array $entry): bool => $entry['value'] === 'de'));
        self::assertSame('German', $german[0]['label'] ?? null);
        self::assertContains('ger', $german[0]['aliases'] ?? []);
        self::assertSame(array_keys($this->suggestions(self::createStub(TrackValueCountRepository::class))->languageNames()), array_column($entries, 'value'));
        self::assertNotContains('und', array_column($entries, 'value'));
        self::assertNotContains('en-US', array_column($entries, 'value'));
    }

    public function testTheLibraryListsKeepKnownLanguagesAndNameEachFormat(): void
    {
        $values = self::createStub(TrackValueCountRepository::class);
        $values->method('languages')->willReturnCallback(static fn(StreamKind $kind): Result => Result::successWithArray(
            $kind === StreamKind::Audio ? ['EN', 'JA', 'QAA', 'en', 'TL'] : ['EN'],
        ));
        $values->method('formats')->willReturnCallback(static fn(StreamKind $kind): Result => Result::successWithArray(
            $kind === StreamKind::Audio ? ['AAC', 'MLP FBA'] : ['UTF-8', 'PGS'],
        ));

        $library = $this->suggestions($values)->library();

        self::assertSame(['en', 'ja', 'tl'], $library['languages']['audio']);
        self::assertSame(['en'], $library['languages']['text']);
        self::assertSame([['value' => 'AAC', 'label' => 'AAC'], ['value' => 'MLP FBA', 'label' => 'TrueHD']], $library['formats']['audio']);
        self::assertSame([['value' => 'UTF-8', 'label' => 'SRT'], ['value' => 'PGS', 'label' => 'PGS']], $library['formats']['text']);
    }

    public function testAFailedReadLeavesItsListEmpty(): void
    {
        $values = self::createStub(TrackValueCountRepository::class);
        $values->method('languages')->willReturn(Result::databaseFailure('locked'));
        $values->method('formats')->willReturn(Result::successWithArray(['AAC']));

        $library = $this->suggestions($values)->library();

        self::assertSame(['audio' => [], 'text' => []], $library['languages']);
        self::assertSame([['value' => 'AAC', 'label' => 'AAC']], $library['formats']['audio']);
    }

    public function testFailedLanguageAndFormatReadsKeepBothKindsInThePayload(): void
    {
        $values = self::createStub(TrackValueCountRepository::class);
        $values->method('languages')->willReturn(Result::databaseFailure('locked'));
        $values->method('formats')->willReturn(Result::databaseFailure('locked'));

        self::assertSame(['languages' => ['audio' => [], 'text' => []], 'formats' => ['audio' => [], 'text' => []]], $this->suggestions($values)->library());
    }

    public function testStoredLanguageWhitespaceIsTrimmedBeforeDeduplication(): void
    {
        $values = self::createStub(TrackValueCountRepository::class);
        $values->method('languages')->willReturn(Result::successWithArray([' EN ', 'en', ' JA ']));
        $values->method('formats')->willReturn(Result::successWithArray([]));

        self::assertSame(['audio' => ['en', 'ja'], 'text' => ['en', 'ja']], $this->suggestions($values)->library()['languages']);
    }

    private function suggestions(TrackValueCountRepository $values): TrackPresetSuggestions
    {
        return new TrackPresetSuggestions($values, new LanguageCatalog(new LanguageUtils()), self::createStub(ResultHandler::class));
    }
}
