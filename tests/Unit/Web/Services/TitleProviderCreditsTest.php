<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Web\Presenters\ProviderCredit;
use App\Web\Services\TitleProviderCredits;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\TitleProviderCreditsFactory;

/**
 * The detail band's provider credits: TheTVDB, whose terms ask for a direct link wherever its
 * data shows, once one of its connections that is on answered for the title, and never TMDB, whose
 * terms ask for the About page alone.
 */
final class TitleProviderCreditsTest extends TestCase
{
    private SqliteConnection $db;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        self::assertTrue($this->db->exec('CREATE TABLE connections (id INTEGER PRIMARY KEY, config_key TEXT, type TEXT, deleted_at TEXT, enabled INTEGER NOT NULL DEFAULT 1)'));
        self::assertTrue($this->db->exec('CREATE TABLE metadataprovider_titles (media_title_id INTEGER, connection_id INTEGER, provider_id TEXT, fetched_at TEXT)'));
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type, deleted_at) VALUES (5, 'tmdb', 'themoviedb', NULL), (6, 'tvdb', 'thetvdb', NULL), (7, 'tvdb_old', 'thetvdb', '2026-11-01 00:00:00')"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES
            (1, 5, '1399', '2026-11-14 12:00:00'), (1, 6, '121361', '2026-11-14 12:00:00'),
            (2, 6, '', '2026-11-14 12:00:00'), (3, 6, '81189', NULL), (4, 7, '81189', '2026-11-14 12:00:00')"));
    }

    public function testATitleTheTvdbAnsweredCreditsItWithALinkToItsSite(): void
    {
        self::assertSame(['thetvdb'], $this->credits()->forTitle(1));
    }

    public function testNoAnswerAFailedFetchOrADeletedConnectionCreditsNothing(): void
    {
        self::assertSame([], $this->credits()->forTitle(2), 'A row with no provider id holds none of its data.');
        self::assertSame([], $this->credits()->forTitle(3), 'A row never fetched holds none of its data.');
        self::assertSame([], $this->credits()->forTitle(4), 'A deleted connection is no source.');
        self::assertSame([], $this->credits()->forTitle(null));
    }

    /**
     * A connection that is off keeps its rows, but the merge reads only the rows of a connection that
     * is on, so its data no longer shows and it is credited for nothing.
     */
    public function testAConnectionThatIsOffCreditsNothing(): void
    {
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, type, deleted_at, enabled) VALUES (8, 'tvdb_off', 'thetvdb', NULL, 0)"));
        self::assertTrue($this->db->exec("INSERT INTO metadataprovider_titles VALUES (9, 8, '305288', '2026-11-14 12:00:00')"));

        self::assertSame([], $this->credits()->forTitle(9), 'The merge reads nothing of a connection that is off.');
    }

    public function testTheCreditLinksTheMarkAndOpensInANewTab(): void
    {
        $html = ProviderCredit::html('Metadata', 'TheTVDB', '', 'media-detail__metadata-credit', 'https://thetvdb.com');

        self::assertSame(
            '<span class="provider-credit media-detail__metadata-credit">Metadata from <a class="provider-credit-link" href="https://thetvdb.com" target="_blank" rel="noopener noreferrer"><span class="provider-credit-name">TheTVDB</span></a></span>',
            $html,
        );
        self::assertStringNotContainsString('<a ', ProviderCredit::html('Metadata', 'TMDB', 'tmdb-attribution.svg'));
    }

    /** Each provider is credited once with its own mark and link, and TMDB names no link. */
    public function testTheCreditsByTypeNameEachProviderOnceWithItsMarkAndLink(): void
    {
        self::assertSame(
            '<span class="provider-credit">Metadata from <a class="provider-credit-link" href="https://thetvdb.com" target="_blank" rel="noopener noreferrer"><span class="provider-credit-name">TheTVDB</span></a></span>'
            . '<span class="provider-credit">Metadata from <img class="provider-credit-logo" src="/assets/img/tmdb-attribution.svg" alt="TMDB"></span>',
            ProviderCredit::forTypes('Metadata', ['thetvdb', 'themoviedb', 'thetvdb']),
        );
        self::assertSame('', ProviderCredit::forTypes('Metadata', []));
    }

    private function credits(): TitleProviderCredits
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);

        return TitleProviderCreditsFactory::over($main);
    }
}
