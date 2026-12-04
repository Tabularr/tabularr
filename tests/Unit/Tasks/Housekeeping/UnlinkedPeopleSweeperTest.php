<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Housekeeping;

use App\Config\SettingsRegistry;
use App\Core\Utils\DbClock;
use App\Core\Utils\RowCast;
use App\Library\Identity\PeopleRepository;
use App\Tasks\Housekeeping\UnlinkedPeopleSweeper;
use Tests\Support\LibraryMutationDatabaseTest;

/**
 * The sweep deletes a person no credit names once the row is older than the grace, and keeps
 * a credited person and one a sync wrote within the grace.
 */
final class UnlinkedPeopleSweeperTest extends LibraryMutationDatabaseTest
{
    public function testOnlyAnUncreditedPersonPastTheGraceIsDeleted(): void
    {
        $old = $this->hoursAgo(SettingsRegistry::UNLINKED_PERSON_GRACE_HOURS + 1);
        $recent = $this->hoursAgo(1);
        $this->exec('PRAGMA foreign_keys = OFF');
        $this->exec("INSERT INTO people (id, name, mediaserver_person_key, created_at, updated_at) VALUES
            (1, 'Uncredited', 'k1', '{$old}', '{$old}'),
            (2, 'Title credit', 'k2', '{$old}', '{$old}'),
            (3, 'Track credit', NULL, '{$old}', '{$old}'),
            (4, 'Just resolved', 'k4', '{$recent}', '{$recent}'),
            (5, 'Old but just updated', 'k5', '{$old}', '{$recent}')");
        $this->exec("INSERT INTO media_title_people (media_title_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (1, 2, 'actor', 0, '{$old}', '{$old}')");
        $this->exec("INSERT INTO media_entry_people (media_entry_id, person_id, role_kind, sort_order, created_at, updated_at) VALUES (1, 3, 'composer', 0, '{$old}', '{$old}')");

        $swept = $this->sweeper()->run();

        self::assertTrue($swept->isSuccess(), $swept->getMessage());
        self::assertSame(1, $swept->getValue());
        self::assertSame([2, 3, 4, 5], array_map(
            static fn(array $row): int => RowCast::int($row['id'] ?? null),
            $this->rows('SELECT id FROM people ORDER BY id'),
        ));
        self::assertSame(0, $this->sweeper()->run()->getValue());
    }

    private function sweeper(): UnlinkedPeopleSweeper
    {
        return new UnlinkedPeopleSweeper(new PeopleRepository($this->main, $this->factory, $this->logger), $this->logger);
    }

    private function hoursAgo(int $hours): string
    {
        return (new \DateTimeImmutable(DbClock::now(), new \DateTimeZone('UTC')))->modify('-' . $hours . ' hours')->format(DbClock::FORMAT);
    }
}
