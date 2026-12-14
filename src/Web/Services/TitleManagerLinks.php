<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Database\MainDatabase;
use App\Core\Database\SqlFragment;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\MediaManager\MediaManagerWinningRow;

/**
 * The link to each of many titles in the media manager that holds it, such as Radarr for a
 * movie, built from what the database holds, so a page that lists titles sends no request to
 * the manager. A title gets the manager whose row the detail panel shows, and only a manager
 * whose connection is on, so a title no manager in use holds has no link.
 */
final class TitleManagerLinks
{
    private readonly SqliteStatementRunner $runner;

    public function __construct(
        MainDatabase $mainDatabase,
        LoggerInterface $logger,
        SqliteRunnerFactory $sqliteRunnerFactory,
        private readonly MediaRowEnricher $enricher,
    ) {
        $this->runner = $sqliteRunnerFactory->createStatementRunner($mainDatabase->getDb(), $logger, SqliteRetryPolicy::defaultRead());
    }

    /**
     * The manager link of each title that has one, keyed by title id.
     *
     * @param list<int> $titleIds
     * @return Result<array<int, array{label: string, type: string, url: string}>>
     */
    public function forTitles(array $titleIds): Result
    {
        $titleIds = array_values(array_unique(array_filter($titleIds, static fn(int $id): bool => $id > 0)));
        if ($titleIds === []) {
            return Result::successWithArray([]);
        }
        $in = SqlFragment::inList('mt.id', $titleIds, new SqlPlaceholderAllocator('manager_link'));
        /* sql-identifier: the winning row builder gives static SQL over the literal alias mt */
        $rows = $this->runner->fetchAll(
            'SELECT mt.id AS title_id, mmt.connection_id, mmt.slug, mmt.musicbrainz_release_group_id
               FROM media_titles mt
               JOIN mediamanager_titles mmt ON mmt.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id') . '
              WHERE ' . $in->sql,
            $in->bindings,
            'title manager links',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $titles = [];
        foreach ($rows->getValue() as $row) {
            $titles[RowCast::int($row['title_id'] ?? null)] = [
                'connectionId' => RowCast::int($row['connection_id'] ?? null),
                'slug'         => RowCast::string($row['slug'] ?? null),
                'albumId'      => RowCast::nullableString($row['musicbrainz_release_group_id'] ?? null),
            ];
        }
        $links = [];
        foreach ($this->enricher->buildMediaManagerLinks($titles) as $titleId => $link) {
            if ($link['available'] && $link['in_use'] && $link['url'] !== '') {
                $links[$titleId] = ['label' => $link['label'], 'type' => $link['type'], 'url' => $link['url']];
            }
        }

        return Result::successWithArray($links);
    }
}
