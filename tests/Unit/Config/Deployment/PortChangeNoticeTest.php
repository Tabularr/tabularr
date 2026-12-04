<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Deployment;

use App\Config\Deployment\PortChangeNotice;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/** The record of a port change that waits for the webhooks Setup added to follow it. */
final class PortChangeNoticeTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** Every port Tabularr served before is kept, because a webhook can still call any of them. */
    public function testItKeepsEveryFormerPortAndTheNewOne(): void
    {
        $notice = new PortChangeNotice($this->createTemporaryDirectory('port-notice') . '/runtime/' . PortChangeNotice::FILE_NAME);
        self::assertNull($notice->read());

        self::assertTrue($notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T10:00:00Z'))->isSuccess());
        self::assertSame(['from' => [7676], 'to' => 7677, 'at' => '2026-12-01T10:00:00+00:00', 'reached' => []], $notice->read());

        self::assertTrue($notice->record(7677, 7678, new DateTimeImmutable('2026-12-01T11:00:00Z'))->isSuccess());
        self::assertSame(['from' => [7676, 7677], 'to' => 7678, 'at' => '2026-12-01T11:00:00+00:00', 'reached' => []], $notice->read());
    }

    /** A port changed back to one served before takes that port off the list, and back to the only one ends the record. */
    public function testAPortChangedBackLeavesNothingToMoveFromIt(): void
    {
        $notice = new PortChangeNotice($this->createTemporaryDirectory('port-notice-back') . '/' . PortChangeNotice::FILE_NAME);
        self::assertTrue($notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T10:00:00Z'))->isSuccess());

        self::assertTrue($notice->record(7677, 7676, new DateTimeImmutable('2026-12-01T11:00:00Z'))->isSuccess());
        self::assertSame(['from' => [7677], 'to' => 7676, 'at' => '2026-12-01T11:00:00+00:00', 'reached' => []], $notice->read());

        self::assertTrue($notice->clear()->isSuccess());
        self::assertNull($notice->read());
    }

    /**
     * The apps a move reached are kept beside the ports, so the offer names only the apps that are
     * left, and a later port change forgets them, because each then calls a former port again.
     */
    public function testItKeepsTheAppsAMoveReachedUntilThePortChangesAgain(): void
    {
        $notice = new PortChangeNotice($this->createTemporaryDirectory('port-notice-reached') . '/' . PortChangeNotice::FILE_NAME);
        self::assertTrue($notice->markReached(['radarr'])->isSuccess(), 'with no record there is nothing to mark');
        self::assertNull($notice->read());
        self::assertTrue($notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T10:00:00Z'))->isSuccess());

        self::assertTrue($notice->markReached(['radarr'])->isSuccess());
        self::assertTrue($notice->markReached(['lidarr', 'radarr'])->isSuccess());

        self::assertSame(['from' => [7676], 'to' => 7677, 'at' => '2026-12-01T10:00:00+00:00', 'reached' => ['radarr', 'lidarr']], $notice->read());

        self::assertTrue($notice->record(7677, 7678, new DateTimeImmutable('2026-12-01T11:00:00Z'))->isSuccess());
        self::assertSame(['from' => [7676, 7677], 'to' => 7678, 'at' => '2026-12-01T11:00:00+00:00', 'reached' => []], $notice->read());
    }

    /** A file that holds no record reads as none, so a damaged file offers nothing rather than nonsense. */
    public function testADamagedFileReadsAsNoRecord(): void
    {
        $path = $this->createTemporaryDirectory('port-notice-damaged') . '/' . PortChangeNotice::FILE_NAME;
        file_put_contents($path, '{"from": ["x"], "to": 0}');

        self::assertNull((new PortChangeNotice($path))->read());
    }
}
