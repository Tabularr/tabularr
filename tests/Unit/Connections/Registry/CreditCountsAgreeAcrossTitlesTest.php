<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionInUseSql;
use App\Core\Utils\RowCast;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The read of one title's credits and the read over the whole library pick the same credits.
 * {@see ConnectionInUseSql::creditCounts()} seeks each title's main provider, and
 * {@see ConnectionInUseSql::creditCountsAcrossTitles()} reads every title's main provider once, so
 * the two forms are written apart, and a title whose cast the Cast tab shows would otherwise count
 * other people in a filter's suggested values or a column's population.
 */
final class CreditCountsAgreeAcrossTitlesTest extends LibraryMutationDatabaseTest
{
    public function testBothFormsCountTheSameCreditsOnRandomLibraries(): void
    {
        $now = '2026-12-04 00:00:00';
        $counted = 0;
        for ($seed = 1; $seed <= 60; $seed++) {
            mt_srand($seed);
            foreach (['media_title_people', 'media_title_metadata_choices', 'people', 'media_titles', 'connections', 'app_settings'] as $table) {
                $this->exec('DELETE FROM ' . $table);
            }
            $connections = [];
            foreach ([[1, 'thetvdb'], [2, 'themoviedb'], [3, 'themoviedb'], [4, 'plex'], [5, 'thetvdb']] as [$id, $type]) {
                $enabled = mt_rand(0, 3) > 0 ? 1 : 0;
                $deleted = mt_rand(0, 5) === 0 ? "'{$now}'" : 'NULL';
                $this->exec("INSERT INTO connections (id, config_key, name, type, enabled, deleted_at) VALUES ({$id}, '{$type}-{$id}', '{$type} {$id}', '{$type}', {$enabled}, {$deleted})");
                $connections[$id] = $type;
            }
            $precedence = [
                null,
                '["servarr","nfo","plex","jellyfin","emby","thetvdb","themoviedb","mediainfo"]',
                '["servarr","nfo","plex","jellyfin","emby","themoviedb","thetvdb","mediainfo"]',
                '["themoviedb","servarr","nfo","plex"]',
            ][mt_rand(0, 3)];
            if ($precedence !== null) {
                $this->exec("INSERT INTO app_settings (setting_key, setting_value) VALUES ('metadata.source_precedence', '{$precedence}')");
            }
            for ($person = 1; $person <= 6; $person++) {
                $this->exec("INSERT INTO people (id, name, created_at, updated_at) VALUES ({$person}, 'P{$person}', '{$now}', '{$now}')");
            }
            for ($title = 1; $title <= 8; $title++) {
                $this->exec("INSERT INTO media_titles (id, title_path, kind, created_at, updated_at) VALUES ({$title}, '/m/T{$title}', 'movie', '{$now}', '{$now}')");
                $first = [null, 'thetvdb', 'themoviedb', 'plex', 'servarr'][mt_rand(0, 4)];
                if ($first !== null || mt_rand(0, 1) === 1) {
                    $value = $first === null ? 'NULL' : "'{$first}'";
                    $this->exec("INSERT INTO media_title_metadata_choices (media_title_id, first_source, chosen_at) VALUES ({$title}, {$value}, '{$now}')");
                }
                $sources = [[null, null], [1, null], [2, null], [3, null], [5, null], [null, 4], [0, null], [2, 4]];
                $used = [];
                for ($n = mt_rand(0, 6); $n > 0; $n--) {
                    [$provider, $server] = $sources[mt_rand(0, count($sources) - 1)];
                    $person = mt_rand(1, 6);
                    $key = $person . '/' . ($provider ?? 0);
                    if (isset($used[$key])) {
                        continue;
                    }
                    $used[$key] = true;
                    $this->exec(sprintf(
                        "INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at, provider_connection_id, server_connection_id)
                         VALUES (%d, %d, 'actor', %d, '%s', '%s', %s, %s)",
                        $title,
                        $person,
                        $n,
                        $now,
                        $now,
                        $provider === null ? 'NULL' : (string) $provider,
                        $server === null ? 'NULL' : (string) $server,
                    ));
                }
            }

            $one = $this->ids('SELECT p.id FROM media_title_people p WHERE ' . ConnectionInUseSql::creditCounts('p') . ' ORDER BY p.id');
            $all = $this->ids('SELECT p.id FROM media_title_people p WHERE ' . ConnectionInUseSql::creditCountsAcrossTitles('p') . ' ORDER BY p.id');

            $counted += count($one);
            self::assertSame($one, $all, 'Seed ' . $seed . ' with Metadata Priority ' . ($precedence ?? 'unset'));
        }
        self::assertGreaterThan(100, $counted, 'The random libraries count credits, so the two forms are compared on something.');
    }

    /** @return list<int> */
    private function ids(string $sql): array
    {
        $result = $this->main->getDb()->query($sql);
        self::assertNotFalse($result, $this->main->getDb()->lastErrorMsg());
        $ids = [];
        while (($row = $result->fetchArray(SQLITE3_NUM)) !== false) {
            $ids[] = RowCast::int($row[0] ?? null);
        }

        return $ids;
    }
}
