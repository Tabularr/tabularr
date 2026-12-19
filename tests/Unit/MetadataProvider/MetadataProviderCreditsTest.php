<?php

declare(strict_types=1);

namespace Tests\Unit\MetadataProvider;

use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Library\Merge\MediaTitleOwedMergeRepository;
use App\Library\Owed\OwedWorkLedger;
use App\MetadataProvider\MetadataProviderCredits;
use App\MetadataProvider\Models\MetadataProviderCredit;
use PHPUnit\Framework\TestCase;
use Tests\Support\MediaServerSatelliteDatabase;
use Tests\Support\OwedWorkViews;

/**
 * The credits a provider's answer writes, and the merge a title owes once an answer without credits
 * took the provider's cast away, so the people of its NFO file fill in again.
 */
final class MetadataProviderCreditsTest extends TestCase
{
    use MediaServerSatelliteDatabase;

    private const string NOW = '2026-11-28 12:00:00';
    private const int TMDB = 9;
    private const int TVDB = 8;

    protected function setUp(): void
    {
        $this->setUpSatelliteDatabase();
        foreach ([1, 2] as $titleId) {
            $this->db()->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$titleId}, '/m/{$titleId}', 'movie', 'n', 'n')");
            $this->db()->exec("INSERT INTO nfo_files (id, file_path, role_kind, media_title_id, file_size, file_mtime, state_kind, created_at, updated_at)
                VALUES ({$titleId}, '/m/{$titleId}/movie.nfo', 'movie', {$titleId}, 1, 1, 'read', 'n', 'n')");
            $people = $titleId === 1 ? "'{\"actor\":[{\"name\":\"Bruce Leung Siu-Lung\",\"role\":\"Lao Longtou\"}]}'" : 'NULL';
            $this->db()->exec("INSERT INTO nfo_titles (nfo_file_id, media_title_id, is_winner, people_json, created_at, updated_at) VALUES ({$titleId}, {$titleId}, 1, {$people}, 'n', 'n')");
        }
        OwedWorkViews::create($this->db());
    }

    /** TMDB's own answer without credits takes its cast away, and the title whose NFO file names people owes a merge. */
    public function testAnAnswerThatTakesTheCastAwayOwesAMergeWhereAnNfoFileNamesPeople(): void
    {
        foreach ([1, 2] as $titleId) {
            self::ok($this->credits()->write($titleId, self::TMDB, [new MetadataProviderCredit('1', 'Wang Shuangbao', 'actor', 'Drunkard')], self::NOW));
        }
        self::assertSame([], $this->owed());

        foreach ([1, 2] as $titleId) {
            self::ok($this->credits()->write($titleId, self::TMDB, [], self::NOW));
        }

        self::assertSame(0, $this->rowCount('SELECT COUNT(*) FROM media_title_people'));
        self::assertSame([1], $this->owed());
    }

    /** TheTVDB's answer without credits leaves TMDB's cast as it is, so nothing is owed. */
    public function testAnAnswerWithoutCreditsOfAnotherConnectionOwesNothing(): void
    {
        self::ok($this->credits()->write(1, self::TMDB, [new MetadataProviderCredit('1', 'Wang Shuangbao', 'actor', 'Drunkard')], self::NOW));

        self::ok($this->credits()->write(1, self::TVDB, [], self::NOW));

        self::assertSame(1, $this->rowCount('SELECT COUNT(*) FROM media_title_people WHERE provider_connection_id = ' . self::TMDB));
        self::assertSame([], $this->owed());
    }

    private function credits(): MetadataProviderCredits
    {
        $logger = self::createStub(LoggerInterface::class);

        return new MetadataProviderCredits($this->people(), new MediaTitleOwedMergeRepository($this->mainDatabase(), $logger, new SqliteRunnerFactory(), new OwedWorkLedger($this->mainDatabase(), $logger, new SqliteRunnerFactory())));
    }

    /** @return list<int> */
    private function owed(): array
    {
        $result = $this->db()->query('SELECT media_title_id FROM owed_title_merges ORDER BY media_title_id');
        self::assertNotFalse($result);
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = Cast::toInt($row[0]);
        }

        return $ids;
    }

    /**
     * @template T
     * @param Result<T> $result
     * @return T
     */
    private static function ok(Result $result): mixed
    {
        self::assertTrue($result->isSuccess(), $result->getMessage());

        return $result->getValue();
    }
}
