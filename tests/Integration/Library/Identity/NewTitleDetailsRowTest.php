<?php

declare(strict_types=1);

namespace Tests\Integration\Library\Identity;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Library\Identity\MediaIdentityRepository;
use App\Library\ValueObjects\TitleMetadata;
use App\Web\Query\FilterColumns;
use App\Web\Query\FilterValueConditions;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\Web\SearchDatabaseTest;

/**
 * Pins that a new title has a details row from the start, which a Release Date filter relies on:
 * it reads `media_title_details` alone, so a title whose date only a provider gives is found only
 * when the title has a row there.
 */
final class NewTitleDetailsRowTest extends SearchDatabaseTest
{
    public function testANewTitleHasAnEmptyDetailsRow(): void
    {
        $id = $this->createTitle('/media/Series/Gamma Ray Show');

        self::assertSame([['media_title_id' => $id, 'release_date' => null, 'status' => null]], $this->rows(SqlFragment::raw('SELECT media_title_id, release_date, status FROM media_title_details')));
    }

    public function testADateFilterFindsANewTitleWhoseDateOnlyAProviderGives(): void
    {
        $this->insert('connections', ['id' => 1, 'config_key' => 'tmdb', 'name' => 'TMDB', 'type' => 'themoviedb', 'enabled' => 1]);
        $id = $this->createTitle('/media/Series/Gamma Ray Show');
        $this->insert('media_items', ['id' => 50, 'media_title_id' => $id]);
        $this->insert('metadataprovider_titles', ['media_title_id' => $id, 'connection_id' => 1, 'service' => 'themoviedb', 'provider_id' => '811111',
            'match_kind' => 'search', 'year' => 2019, 'release_date' => '2019-06-01', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00']);
        $alloc = new SqlPlaceholderAllocator();
        $select = FilterColumns::shownDateSemiJoinSelect(static fn(string $column): ?SqlFragment => FilterValueConditions::buildColumnCondition(
            $column,
            'eq',
            ['2019-06-01'],
            FilterValueConditions::resolveFilterFieldMeta('title', 'release_date'),
            $alloc,
        ));
        self::assertNotNull($select);

        self::assertSame([['id' => 50]], $this->rows($select));
    }

    private function createTitle(string $path): int
    {
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $created = (new MediaIdentityRepository($main, new SpyLogger(), new SqliteRunnerFactory()))
            ->createTitle(new TitleMetadata($path, basename($path), null, null, null, 'series'), '2026-12-14 00:00:00');
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }
}
