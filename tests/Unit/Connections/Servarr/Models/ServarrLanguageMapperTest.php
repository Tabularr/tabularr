<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Models;

use App\Connections\Servarr\Models\ServarrLanguageMapper;
use App\Core\Utils\Cast;
use App\Core\Utils\LanguageUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ServarrLanguageMapperTest extends TestCase
{
    /** Part of `GET /api/v3/language` on Radarr 7.0.3, in its own order, which is by name. */
    private const array RADARR_7 = [
        -1 => 'Any', -2 => 'Original', 0 => 'Unknown', 51 => 'Afrikaans', 31 => 'Arabic', 34 => 'Bengali',
        7 => 'Dutch', 1 => 'English', 19 => 'Flemish', 2 => 'French', 4 => 'German', 26 => 'Hindi', 58 => 'Irish',
        8 => 'Japanese', 18 => 'Portuguese', 30 => 'Portuguese (Brazil)', 27 => 'Romanian', 3 => 'Spanish',
        37 => 'Spanish (Latino)',
    ];

    /** The same languages on Radarr 6.3, which has no Irish. */
    private const array RADARR_6 = [
        -1 => 'Any', -2 => 'Original', 0 => 'Unknown', 51 => 'Afrikaans', 31 => 'Arabic', 34 => 'Bengali',
        7 => 'Dutch', 1 => 'English', 19 => 'Flemish', 2 => 'French', 4 => 'German', 26 => 'Hindi',
        8 => 'Japanese', 18 => 'Portuguese', 30 => 'Portuguese (Brazil)', 27 => 'Romanian', 3 => 'Spanish',
        37 => 'Spanish (Latino)',
    ];

    /** Part of `GET /api/v3/language` on Sonarr 4.0.20, which numbers Arabic and Hindi differently. */
    private const array SONARR_4 = [
        -2 => 'Original', 0 => 'Unknown', 26 => 'Arabic', 7 => 'Dutch', 1 => 'English', 2 => 'French',
        4 => 'German', 15 => 'Norwegian', 27 => 'Hindi', 8 => 'Japanese', 18 => 'Portuguese',
        33 => 'Portuguese (Brazil)', 3 => 'Spanish', 34 => 'Spanish (Latino)', 19 => 'Flemish',
    ];

    private ServarrLanguageMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new ServarrLanguageMapper(new LanguageUtils());
    }

    public function testAFileLanguageIsReadByItsName(): void
    {
        self::assertSame('HI', $this->mapper->getIso2FromArrLanguage(['id' => 26, 'name' => 'Hindi']));
        self::assertSame('AR', $this->mapper->getIso2FromArrLanguage(['id' => 26, 'name' => 'Arabic']));
        self::assertSame('GA', $this->mapper->getIso2FromArrLanguage(['id' => 58, 'name' => 'Irish']));
    }

    public function testUnknownOriginalAndNamelessLanguagesReadAsNothing(): void
    {
        self::assertNull($this->mapper->getIso2FromArrLanguage(['id' => 0, 'name' => 'Unknown']));
        self::assertNull($this->mapper->getIso2FromArrLanguage(['id' => -2, 'name' => 'Original']));
        self::assertNull($this->mapper->getIso2FromArrLanguage(['id' => 1]));
        self::assertNull($this->mapper->getIso2FromArrLanguage([]));
    }

    public function testFileLanguagesAreReadEachOnceInOrder(): void
    {
        $languages = [['id' => 8, 'name' => 'Japanese'], ['id' => 1, 'name' => 'English'], ['name' => 'English'], ['id' => 0, 'name' => 'Unknown']];

        self::assertSame(['JA', 'EN'], $this->mapper->getIso2FromArrLanguages($languages));
        self::assertSame([], $this->mapper->getIso2FromArrLanguages([]));
    }

    public function testFileLanguagesSkipAnEntryThatIsNotAnObject(): void
    {
        $languages = [['id' => 1, 'name' => 'English'], 'not-an-array', ['id' => 2, 'name' => 'French']];

        /** @phpstan-ignore argument.type */
        self::assertSame(['EN', 'FR'], $this->mapper->getIso2FromArrLanguages($languages));
    }

    public function testThePayloadCarriesTheInstancesOwnIdsInIdOrder(): void
    {
        self::assertSame(
            [['id' => 1, 'name' => 'English'], ['id' => 26, 'name' => 'Hindi'], ['id' => 31, 'name' => 'Arabic']],
            $this->mapper->buildEditorLanguagesPayload(self::RADARR_7, ['AR', 'HI', 'EN'], []),
        );
        self::assertSame(
            [['id' => 1, 'name' => 'English'], ['id' => 26, 'name' => 'Arabic'], ['id' => 27, 'name' => 'Hindi']],
            $this->mapper->buildEditorLanguagesPayload(self::SONARR_4, ['AR', 'HI', 'EN'], []),
        );
    }

    public function testALanguageTheInstanceDoesNotListIsNeverSent(): void
    {
        self::assertSame([['id' => 58, 'name' => 'Irish']], $this->mapper->buildEditorLanguagesPayload(self::RADARR_7, ['GA'], []));
        self::assertSame([], $this->mapper->buildEditorLanguagesPayload(self::RADARR_6, ['GA'], []));
        self::assertSame([['id' => 1, 'name' => 'English']], $this->mapper->buildEditorLanguagesPayload(self::RADARR_6, ['GA', 'EN'], []));
    }

    public function testInvalidAndRepeatedCodesDoNotHideLaterLanguages(): void
    {
        self::assertSame(
            [['id' => 1, 'name' => 'English'], ['id' => 2, 'name' => 'French'], ['id' => 4, 'name' => 'German']],
            $this->mapper->buildEditorLanguagesPayload(self::SONARR_4, ['invalid', 'XX', 'DE', 'EN', 'en', 'FR'], []),
        );
        self::assertSame([], $this->mapper->buildEditorLanguagesPayload(self::SONARR_4, [], []));
        self::assertSame([], $this->mapper->buildEditorLanguagesPayload([], ['EN'], []));
    }

    public function testARegionalVariantGivesWayToTheMainLanguage(): void
    {
        self::assertSame(
            [['id' => 3, 'name' => 'Spanish'], ['id' => 7, 'name' => 'Dutch'], ['id' => 18, 'name' => 'Portuguese']],
            $this->mapper->buildEditorLanguagesPayload(self::RADARR_7, ['NL', 'PT', 'ES'], []),
        );
    }

    public function testTheMainLanguageIsChosenByNameNotByTheLowestId(): void
    {
        $variantFirst = [5 => 'Portuguese (Brazil)', 9 => 'Flemish', 18 => 'Portuguese', 30 => 'Dutch'];

        self::assertSame(
            [['id' => 18, 'name' => 'Portuguese'], ['id' => 30, 'name' => 'Dutch']],
            $this->mapper->buildEditorLanguagesPayload($variantFirst, ['PT', 'NL'], []),
        );
        self::assertSame([['id' => 9, 'name' => 'Flemish']], $this->mapper->buildEditorLanguagesPayload([9 => 'Flemish'], ['NL'], []));
    }

    public function testARegionalVariantTheRecordHoldsIsKept(): void
    {
        $record = [['id' => 33, 'name' => 'Portuguese (Brazil)'], ['id' => 34, 'name' => 'Spanish (Latino)'], ['id' => 19, 'name' => 'Flemish']];

        self::assertSame(
            [['id' => 1, 'name' => 'English'], ['id' => 19, 'name' => 'Flemish'], ['id' => 33, 'name' => 'Portuguese (Brazil)'], ['id' => 34, 'name' => 'Spanish (Latino)']],
            $this->mapper->buildEditorLanguagesPayload(self::SONARR_4, ['PT', 'ES', 'NL', 'EN'], $record),
        );
    }

    public function testARecordHoldingBothVariantsKeepsBoth(): void
    {
        $record = [['id' => 18, 'name' => 'Portuguese'], ['id' => 30, 'name' => 'Portuguese (Brazil)']];

        self::assertSame(
            [['id' => 1, 'name' => 'English'], ['id' => 18, 'name' => 'Portuguese'], ['id' => 30, 'name' => 'Portuguese (Brazil)']],
            $this->mapper->buildEditorLanguagesPayload(self::RADARR_7, ['PT', 'EN'], $record),
        );
    }

    public function testARecordedLanguageTheChangeDropsIsNotKept(): void
    {
        $record = [['id' => 30, 'name' => 'Portuguese (Brazil)'], ['id' => 1, 'name' => 'English']];

        self::assertSame([['id' => 1, 'name' => 'English']], $this->mapper->buildEditorLanguagesPayload(self::RADARR_7, ['EN'], $record));
    }

    public function testARecordIdIsReadByTheNameTheInstanceListsAndAnUnlistedOneIsNeverSent(): void
    {
        // Radarr's 33 is Persian where Sonarr's is Portuguese (Brazil), and Radarr lists no 99.
        $record = [['id' => 33, 'name' => 'Portuguese (Brazil)'], ['id' => 99, 'name' => 'Spanish (Latino)'], ['name' => 'Flemish'], 'junk'];

        self::assertSame(
            [['id' => 3, 'name' => 'Spanish'], ['id' => 7, 'name' => 'Dutch'], ['id' => 18, 'name' => 'Portuguese']],
            $this->mapper->buildEditorLanguagesPayload(self::RADARR_7, ['PT', 'ES', 'NL'], $record),
        );
    }

    public function testNorwegianBokmalAndNynorskAreSentAsNorwegian(): void
    {
        self::assertSame([['id' => 15, 'name' => 'Norwegian']], $this->mapper->buildEditorLanguagesPayload(self::SONARR_4, ['NB', 'nn', 'NO'], []));
        self::assertSame([], $this->mapper->buildEditorLanguagesPayload(self::RADARR_7, ['NB'], []));
    }

    public function testTheRecordedCodesAreEveryLanguageTheInstanceLists(): void
    {
        self::assertSame(
            ['EN', 'FR', 'ES', 'DE', 'NL', 'JA', 'PT', 'HI', 'RO', 'AR', 'BN', 'AF', 'GA'],
            array_keys($this->mapper->recordedIso2(self::RADARR_7)),
        );
        self::assertArrayNotHasKey('GA', $this->mapper->recordedIso2(self::RADARR_6));
        self::assertSame([], $this->mapper->recordedIso2([0 => 'Unknown', -2 => 'Original', -1 => 'Any']));
    }

    public function testBokmalAndNynorskAreRecordedAsNorwegianUnlessTheInstanceNamesThem(): void
    {
        $recorded = $this->mapper->recordedIso2(self::SONARR_4);
        self::assertSame('NO', $recorded['NO']);
        self::assertSame('NO', $recorded['NB']);
        self::assertSame('NO', $recorded['NN']);
        self::assertArrayNotHasKey('NB', $this->mapper->recordedIso2(self::RADARR_7));

        $withBokmal = [15 => 'Norwegian', 60 => 'Norwegian Bokmal'];
        self::assertSame('NB', $this->mapper->recordedIso2($withBokmal)['NB']);
        self::assertSame([['id' => 60, 'name' => 'Norwegian Bokmal']], $this->mapper->buildEditorLanguagesPayload($withBokmal, ['NB'], []));
    }

    /**
     * Every language each measured version lists reads back as the code it is sent for, and
     * is sent only by an id that version lists.
     */
    #[DataProvider('measuredLists')]
    public function testEveryMeasuredLanguageRoundTrips(string $fixture, int $count): void
    {
        $languageIds = self::measured($fixture);
        self::assertCount($count, $languageIds);

        $recorded = $this->mapper->recordedIso2($languageIds);
        foreach ($languageIds as $id => $name) {
            $iso2 = $this->mapper->getIso2FromArrLanguage(['id' => $id, 'name' => $name]);
            if ($id <= 0) {
                self::assertNull($iso2, "$fixture lists $name as $id");
                continue;
            }
            self::assertNotNull($iso2, "$fixture's $name maps to no code");
            self::assertSame($iso2, $recorded[$iso2] ?? null, "$fixture's $name is not nameable");

            $sent = $this->mapper->buildEditorLanguagesPayload($languageIds, [$iso2], [['id' => $id, 'name' => $name]]);
            self::assertSame([['id' => $id, 'name' => $name]], $sent, "$fixture's $name is not sent as itself");
        }
    }

    /** @return iterable<string, array{string, int}> */
    public static function measuredLists(): iterable
    {
        yield 'Sonarr 4.0.20' => ['sonarr4', 48];
        yield 'Sonarr 5.0.0' => ['sonarr5', 55];
        yield 'Radarr 6.3.0' => ['radarr6', 60];
        yield 'Radarr 7.0.3' => ['radarr7', 61];
    }

    /** @return array<int, string> */
    private static function measured(string $fixture): array
    {
        $rows = json_decode((string) file_get_contents(dirname(__DIR__, 5) . '/tests/Fixtures/Servarr/' . $fixture . '-languages.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        $names = [];
        foreach ($rows as $row) {
            self::assertIsArray($row);
            $names[Cast::toInt($row['id'])] = Cast::toString($row['name']);
        }

        return $names;
    }
}
