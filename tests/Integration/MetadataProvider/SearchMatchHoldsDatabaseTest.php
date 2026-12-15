<?php

declare(strict_types=1);

namespace Tests\Integration\MetadataProvider;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Utils\RowCast;
use App\MetadataProvider\Repositories\MetadataProviderTitleChoiceRepository;
use App\MetadataProvider\SearchMatchHolds;
use App\MetadataProvider\Support\SearchMatchHold;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\SearchDatabaseTest;

/**
 * Pins which titles every file writer holds back, over the migrated schema: a title whose only
 * match is one TMDB or TheTVDB found by searching its name, until a person confirms it. A title an
 * app, a media server, an NFO file, a folder ID, or a confirmed or ID match identifies is written,
 * and so is a title nothing matched. A person's Confirm of the same ID lifts the hold at the click,
 * before the fetch it queues writes the provider row again.
 */
final class SearchMatchHoldsDatabaseTest extends SearchDatabaseTest
{
    private const int TMDB = 1;
    private const int TVDB = 2;
    private const int SONARR = 3;
    private const int PLEX = 4;

    protected function setUp(): void
    {
        parent::setUp();
        $this->insert('connections', ['id' => self::TMDB, 'config_key' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => 1]);
        $this->insert('connections', ['id' => self::TVDB, 'config_key' => 'tvdb', 'name' => 'TVDB', 'type' => 'thetvdb', 'enabled' => 1]);
        $this->insert('connections', ['id' => self::SONARR, 'config_key' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => 1]);
        $this->insert('connections', ['id' => self::PLEX, 'config_key' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => 1]);
    }

    public function testATitleWhoseOnlyMatchIsASearchMatchIsHeldBack(): void
    {
        $this->title(1, 'Searched');
        $this->provider(1, self::TMDB, 'search');

        self::assertSame(['TMDB'], $this->heldBy(1));
    }

    public function testBothProvidersAreNamedInTheirCatalogOrder(): void
    {
        $this->title(1, 'Searched Twice');
        $this->provider(1, self::TMDB, 'search');
        $this->provider(1, self::TVDB, 'search');

        self::assertSame('TVDB and TMDB', SearchMatchHolds::namesText($this->heldBy(1)));
    }

    /** @return iterable<string, array{string}> */
    public static function identifyingMatchKinds(): iterable
    {
        yield 'a person confirmed it' => ['user'];
        yield 'a source gave the id' => ['source_id'];
        yield 'another scheme converted' => ['converted_id'];
        yield 'the folder name holds the id' => ['folder_id'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('identifyingMatchKinds')]
    public function testAnotherMatchOfAnyKindIdentifiesTheTitle(string $kind): void
    {
        $this->title(1, 'Identified');
        $this->provider(1, self::TMDB, 'search');
        $this->provider(1, self::TVDB, $kind);

        self::assertSame([], $this->heldBy(1));
    }

    public function testAMediaManagerOrAMediaServerIdentifiesTheTitle(): void
    {
        $this->title(1, 'In Sonarr');
        $this->provider(1, self::TMDB, 'search');
        $this->insert('mediamanager_titles', ['media_title_id' => 1, 'connection_id' => self::SONARR, 'service' => 'sonarr', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        $this->title(2, 'In Plex');
        $this->provider(2, self::TMDB, 'search');
        $this->insert('mediaserver_titles', ['media_title_id' => 2, 'connection_id' => self::PLEX, 'service' => 'plex', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01', 'matched_another_work' => 0, 'echoes_nfo' => 0]);

        self::assertSame([], $this->heldBy(1));
        self::assertSame([], $this->heldBy(2));
    }

    /** An app, a media server, or a connection that is off identifies nothing, as the merge reads nothing from it. */
    public function testAConnectionThatIsOffIdentifiesNothingAndHoldsNothingBack(): void
    {
        $this->title(1, 'Sonarr Off');
        $this->provider(1, self::TMDB, 'search');
        $this->insert('mediamanager_titles', ['media_title_id' => 1, 'connection_id' => self::SONARR, 'service' => 'sonarr', 'created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        $this->title(2, 'TMDB Off');
        $this->provider(2, self::TMDB, 'search');
        $this->db->exec('UPDATE connections SET enabled = 0 WHERE id IN (' . self::SONARR . ', ' . self::TMDB . ')');
        $this->provider(1, self::TVDB, 'search');

        self::assertSame(['TVDB'], $this->heldBy(1));
        self::assertSame([], $this->heldBy(2));
    }

    /** An id of the title's own comes from an NFO file, the folder name, an app, a server, or a confirmed match. */
    public function testAnIdOfTheTitlesOwnIdentifiesIt(): void
    {
        $this->title(1, 'Own TMDB', ['tmdb_id' => 55]);
        $this->provider(1, self::TMDB, 'search');
        $this->title(2, 'Own IMDb', ['imdb_id' => 'tt0000002']);
        $this->provider(2, self::TVDB, 'search');

        self::assertSame([], $this->heldBy(1));
        self::assertSame([], $this->heldBy(2));
    }

    public function testATitleNothingMatchedIsWrittenFromItsFolderAndFiles(): void
    {
        $this->title(1, 'Unmatched');

        self::assertSame([], $this->heldBy(1));
    }

    public function testEachFileOfAHeldTitleIsHeldAndOthersAreNot(): void
    {
        $this->title(1, 'Searched');
        $this->provider(1, self::TMDB, 'search');
        $this->title(2, 'Confirmed');
        $this->provider(2, self::TMDB, 'user');

        $held = $this->holds()->heldFiles([1, 2, 999]);

        self::assertTrue($held->isSuccess());
        self::assertSame([1 => ['TMDB']], $held->getValue());
        self::assertSame(['TMDB'], $this->holds()->heldByFile(1)->getValue());
        self::assertSame([], $this->holds()->heldByFile(999)->getValue());
    }

    public function testAConfirmOfTheSearchMatchsOwnIdLiftsTheHoldAtTheClick(): void
    {
        $this->title(1, 'Confirmed Before Its Fetch');
        $this->provider(1, self::TMDB, 'search');

        self::assertTrue($this->choices()->confirm(1, 'themoviedb', '1001')->isSuccess());

        self::assertSame([], $this->heldBy(1));
        self::assertSame([], $this->holds()->heldFiles([1])->getValue());
    }

    public function testAConfirmOfAnotherIdLiftsNothingUntilItsFetchWritesTheRow(): void
    {
        $this->title(1, 'Confirmed To Another Record');
        $this->provider(1, self::TMDB, 'search');

        self::assertTrue($this->choices()->confirm(1, 'themoviedb', '777')->isSuccess());

        self::assertSame(['TMDB'], $this->heldBy(1));
    }

    /**
     * The Confirm lifts its own provider's hold, and the provider whose search match nobody
     * confirmed still holds the title, because the confirmed row is still the search's row until
     * its fetch writes it as the person's match.
     */
    public function testAConfirmOfOneProviderLeavesTheOtherProvidersHold(): void
    {
        $this->title(1, 'Searched Twice');
        $this->provider(1, self::TMDB, 'search');
        $this->provider(1, self::TVDB, 'search');

        self::assertTrue($this->choices()->confirm(1, 'themoviedb', '1001')->isSuccess());

        self::assertSame(['TVDB'], $this->heldBy(1));
    }

    public function testClearDecisionAfterAConfirmHoldsTheTitleAgain(): void
    {
        $this->title(1, 'Cleared');
        $this->provider(1, self::TMDB, 'search');
        self::assertTrue($this->choices()->confirm(1, 'themoviedb', '1001')->isSuccess());

        self::assertTrue($this->choices()->clearMatch(1, 'themoviedb')->isSuccess());

        self::assertSame(['TMDB'], $this->heldBy(1));
    }

    public function testAConfirmOnAnotherTitleOrProviderLiftsNothing(): void
    {
        $this->title(1, 'Searched');
        $this->provider(1, self::TMDB, 'search');
        $this->title(2, 'Other');
        self::assertTrue($this->choices()->confirm(2, 'themoviedb', '1001')->isSuccess());
        self::assertTrue($this->choices()->confirm(1, 'thetvdb', '1001')->isSuccess());

        self::assertSame(['TMDB'], $this->heldBy(1));
    }

    /** Write Artwork Files reads a provider's image from a confirmed search row as from a confirmed one. */
    public function testARowOfAConfirmedSearchMatchFeedsFilesAndAnUnconfirmedOneDoesNot(): void
    {
        $this->title(1, 'Searched Twice');
        $this->provider(1, self::TMDB, 'search');
        $this->provider(1, self::TVDB, 'search');
        self::assertSame([], $this->feedingFiles(1));

        self::assertTrue($this->choices()->confirm(1, 'themoviedb', '1001')->isSuccess());

        self::assertSame([self::TMDB], $this->feedingFiles(1));
    }

    /** @return list<int> */
    private function feedingFiles(int $titleId): array
    {
        $rows = $this->db->query('SELECT p.connection_id FROM metadataprovider_titles p WHERE p.media_title_id = ' . $titleId
            . ' AND ' . SearchMatchHold::rowFeedsFilesSql('p') . ' ORDER BY p.connection_id');
        self::assertNotFalse($rows);
        $out = [];
        while (($row = $rows->fetchArray(SQLITE3_ASSOC)) !== false) {
            $out[] = RowCast::int($row['connection_id'] ?? null);
        }

        return $out;
    }

    private function choices(): MetadataProviderTitleChoiceRepository
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new MetadataProviderTitleChoiceRepository($main, new SpyLogger(), new SqliteRunnerFactory());
    }

    /** @return list<string> */
    private function heldBy(int $titleId): array
    {
        $held = $this->holds()->heldBy($titleId);
        self::assertTrue($held->isSuccess(), $held->getMessage());

        return $held->getValue();
    }

    private function holds(): SearchMatchHolds
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return new SearchMatchHolds($main, new SpyLogger(), new SqliteRunnerFactory());
    }

    private function provider(int $titleId, int $connectionId, string $kind): void
    {
        $this->insert('metadataprovider_titles', [
            'media_title_id' => $titleId,
            'connection_id' => $connectionId,
            'service' => $connectionId === self::TMDB ? 'themoviedb' : 'thetvdb',
            'provider_id' => (string) (1000 + $titleId),
            'match_kind' => $kind,
            'year' => 2019,
            'release_date' => '2019-06-01',
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);
    }
}
