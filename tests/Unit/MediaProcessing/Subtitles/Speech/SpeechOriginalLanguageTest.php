<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Speech;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\LanguageUtils;
use App\MediaProcessing\Subtitles\Speech\SpeechOriginalLanguage;
use PHPUnit\Framework\TestCase;

/**
 * The film's original language comes from what Tabularr holds: the code a metadata provider gave,
 * ISO 639-1 from TMDB or ISO 639-2 from TheTVDB, and the title's merged details after it.
 */
final class SpeechOriginalLanguageTest extends TestCase
{
    private SqliteConnection $db;
    private SpeechOriginalLanguage $languages;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $this->db->exec('CREATE TABLE media_files (id INTEGER PRIMARY KEY, media_item_id INTEGER)');
        $this->db->exec('CREATE TABLE media_items (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL)');
        $this->db->exec('CREATE TABLE metadataprovider_titles (id INTEGER PRIMARY KEY, media_title_id INTEGER NOT NULL, service TEXT, original_language TEXT, original_language_code TEXT)');
        $this->db->exec('CREATE TABLE media_title_details (media_title_id INTEGER PRIMARY KEY, original_language TEXT)');
        foreach ([1, 2, 3, 4] as $id) {
            $this->db->exec("INSERT INTO media_items (id, media_title_id) VALUES ($id, $id)");
            $this->db->exec("INSERT INTO media_files (id, media_item_id) VALUES ($id, $id)");
        }
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $this->languages = new SpeechOriginalLanguage($main, self::createStub(LoggerInterface::class), new SqliteRunnerFactory(), new LanguageUtils());
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testAProvidersCodeGivesTheOriginalLanguage(): void
    {
        $this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, service, original_language, original_language_code) VALUES (1, 'themoviedb', 'Japanese', 'ja')");
        $this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, service, original_language, original_language_code) VALUES (2, 'thetvdb', 'Korean', 'kor')");
        $this->db->exec("INSERT INTO media_title_details (media_title_id, original_language) VALUES (1, 'English')");

        self::assertSame('JA', $this->languages->of(1)->getValue(), 'The provider comes before the merged details.');
        self::assertSame('KO', $this->languages->of(2)->getValue());
    }

    public function testTheTitlesDetailsGiveItWhenNoProviderDid(): void
    {
        $this->db->exec("INSERT INTO metadataprovider_titles (media_title_id, service) VALUES (3, 'themoviedb')");
        $this->db->exec("INSERT INTO media_title_details (media_title_id, original_language) VALUES (3, 'Polish')");

        self::assertSame('PL', $this->languages->of(3)->getValue());
        self::assertSame('', $this->languages->of(4)->getValue(), 'No source gave one.');
    }
}
