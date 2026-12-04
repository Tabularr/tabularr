<?php

declare(strict_types=1);

namespace Tests\Unit\Library\TitleTags\Sync;

use App\Library\TitleTags\Sync\TagNameResolution;
use App\Library\TitleTags\Sync\TagRemoteDeleteOutcome;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncPlan;
use App\Library\TitleTags\Sync\TagSyncPlanRow;
use App\Library\TitleTags\Sync\TagSyncRowKind;
use App\Library\TitleTags\Sync\TagSyncSettings;
use App\Library\TitleTags\Sync\TagSyncSkipReason;
use PHPUnit\Framework\TestCase;

/** The preview's counts and the plain rows a preview renders. */
final class TagSyncPlanTest extends TestCase
{
    public function testCountsSplitImportsIntoCreatedAndLinkedAndSumTheirTitles(): void
    {
        $plan = self::plan();

        self::assertSame(
            ['created' => 1, 'linked' => 2, 'skipped' => 1, 'review' => 1, 'renamed' => 1, 'remote_deleted' => 1, 'archived_in_use' => 0, 'titles' => 35],
            $plan->counts(),
        );
        self::assertCount(3, $plan->rowsOf(TagSyncRowKind::Import));
        self::assertSame([0], array_keys($plan->rowsOf(TagSyncRowKind::Review)));
    }

    public function testATagArchivedBecauseItIsStillUsedIsCountedUnderS25(): void
    {
        $plan = self::plan();
        $plan = TagSyncPlan::of($plan->connection, $plan->settings, true, [
            ...$plan->rows,
            TagSyncPlanRow::remoteDeleted(11, '8', 'used', 9, 'Used', TagRemoteDeleteOutcome::ArchiveInsteadOfDelete),
            TagSyncPlanRow::remoteDeleted(12, '9', 'unused', 10, 'Unused', TagRemoteDeleteOutcome::Delete),
        ]);

        self::assertSame(3, $plan->counts()['remote_deleted']);
        self::assertSame(1, $plan->counts()['archived_in_use']);
        self::assertSame('1 of them archived because the tag is still used', TagSyncPlan::archivedInUseClause(1));
        self::assertSame('2 of them archived because the tags are still used', TagSyncPlan::archivedInUseClause(2));
    }

    public function testRowsBecomePlainValues(): void
    {
        $rows = self::plan()->toArray();

        self::assertSame('import', $rows[0]['kind']);
        self::assertSame('created', $rows[0]['resolution']);
        self::assertSame('Cutoff Met', $rows[0]['tag_label']);
        self::assertSame('style-teal', $rows[0]['color']);
        self::assertTrue($rows[0]['name_taken']);
        self::assertSame('linked_name', $rows[1]['resolution']);
        self::assertSame('Sonarr Main', $rows[1]['linked_connection_name']);
        self::assertSame('filter', $rows[4]['skip_reason']);
        self::assertSame(2, $rows[4]['filter_number']);
        self::assertSame('old', $rows[5]['previous_name']);
        self::assertSame('archive', $rows[6]['delete_outcome']);
    }

    public function testTheFingerprintFollowsTheRowsAlone(): void
    {
        $plan = self::plan();

        self::assertSame($plan->fingerprint(), self::plan()->fingerprint());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $plan->fingerprint());
        $fewer = TagSyncPlan::of($plan->connection, $plan->settings, true, array_slice($plan->rows, 1));
        self::assertNotSame($plan->fingerprint(), $fewer->fingerprint());
    }

    public function testAChosenTagCountsAsLinked(): void
    {
        $chosen = TagNameResolution::chosen(9, 'Waiting For Subs', false);
        $plan = TagSyncPlan::of(
            TagSyncConnection::fromRow(['id' => 3, 'name' => 'Radarr Main', 'type' => 'radarr'], TagSyncSettings::defaults(3)),
            TagSyncSettings::defaults(3),
            true,
            [TagSyncPlanRow::landing(TagSyncRowKind::Import, '8', 'waiting-for-subs', 2, $chosen, null, null, null, null, null)],
        );

        self::assertSame(1, $plan->counts()['linked']);
        self::assertSame('chosen', $plan->toArray()[0]['resolution']);
        self::assertSame(9, $plan->toArray()[0]['tag_id']);
        self::assertFalse($plan->toArray()[0]['name_taken']);
    }

    public function testKnownPlanFingerprintStaysStable(): void
    {
        self::assertSame('5242d7f9a28c16f2940627cbd7e3c21c870d4cd4f9636d586d53f62ccb3a7c16', self::plan()->fingerprint());
    }

    public function testUnencodablePlanFingerprintStaysStable(): void
    {
        $plan = self::plan();
        $invalid = TagSyncPlan::of($plan->connection, $plan->settings, true, [
            TagSyncPlanRow::skip('bad', "\xB1", 2, TagSyncSkipReason::Filter, 2),
        ]);

        self::assertSame('7336aea5a6c484e5c08448169c794991bea4ccbad83ae85c7a6ee6aaf5afbc6f', $invalid->fingerprint());
    }

    private static function plan(): TagSyncPlan
    {
        $created = TagNameResolution::created('Cutoff Met', true, 4);
        $linked = TagNameResolution::linkedName(7, 'Dont DL x265', 'Sonarr Main', false);
        $label = TagNameResolution::label(8, 'Kids', false);

        return TagSyncPlan::of(
            TagSyncConnection::fromRow(['id' => 3, 'name' => 'Radarr Main', 'type' => 'radarr'], TagSyncSettings::defaults(3)),
            TagSyncSettings::defaults(3),
            true,
            [
                TagSyncPlanRow::landing(TagSyncRowKind::Import, '1', 'cutoff-met', 20, $created, 'style-teal', null, null, null, null),
                TagSyncPlanRow::landing(TagSyncRowKind::Import, '2', 'dont-dl-x265', 10, $linked, null, null, null, null, null),
                TagSyncPlanRow::landing(TagSyncRowKind::Import, '3', 'kids', 5, $label, null, null, null, null, null),
                TagSyncPlanRow::landing(TagSyncRowKind::Review, '4', 'anime', 50, $label, null, null, null, null, null),
                TagSyncPlanRow::skip('5', '-mark', 212, TagSyncSkipReason::Filter, 2),
                TagSyncPlanRow::rename(9, '6', 'new', 3, 'old', 8, 'Kids'),
                TagSyncPlanRow::remoteDeleted(10, '7', 'gone', 8, 'Kids', TagRemoteDeleteOutcome::Archive),
            ],
        );
    }
}
