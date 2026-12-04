<?php

declare(strict_types=1);

namespace Tests\Unit\Backup;

use App\Backup\RestoreOutcome;
use PHPUnit\Framework\TestCase;

/** Restore outcomes retain the facts needed after a deferred swap lands. */
final class RestoreOutcomeTest extends TestCase
{
    public function testLandingPreservesTheStoredFactsAndAppendsNewNotes(): void
    {
        $payload = [
            'backup_id' => 9,
            'backup_name' => 'nightly',
            'backup_taken_at' => '2026-10-01 01:00:00',
            'restored_at' => '2026-10-08 02:00:00',
            'safety_backup_name' => 'safety',
            'schedules_realigned' => [],
            'migrating' => true,
            'deferred' => true,
            'config_recovered_path' => 'config.restored-from-backup.json',
            'notes' => ['Existing recovery note'],
        ];
        $outcome = RestoreOutcome::fromArray($payload);
        self::assertSame($payload, $outcome->toArray());

        $landed = $outcome->landedWith(['Nightly scan'], ['New schedule note']);

        $payload['schedules_realigned'] = ['Nightly scan'];
        $payload['deferred'] = false;
        $payload['notes'] = ['Existing recovery note', 'New schedule note'];
        self::assertSame($payload, $landed->toArray());
        self::assertTrue($outcome->deferred);
        self::assertSame(['Existing recovery note'], $outcome->notes);
    }
}
