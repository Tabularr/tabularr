<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Health;

use App\Core\Database\Migration\OwedRefresh;
use App\Core\Database\Migration\OwedRefreshCost;
use App\Core\Health\HealthSeverity;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Library\Health\OwedRefreshHealthCheck;
use App\Library\OwedRefreshes\OpenOwedRefresh;
use App\Library\OwedRefreshes\OpenOwedRefreshes;
use App\Library\OwedRefreshes\OwedRefreshReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\Health\AssertsNotChecked;

/**
 * One sticky Warning while any owed refresh is open, linking to Settings → Libraries.
 *
 * It cannot be dismissed on its own, because each refresh is dismissed on that page.
 */
final class OwedRefreshHealthCheckTest extends TestCase
{
    use AssertsNotChecked;

    public function testAnOpenRefreshRaisesOneStickyWarning(): void
    {
        $refresh = new OwedRefresh('tvmaze_ids', 'scan-and-update', [], 'TVmaze IDs', 'Matches series.', OwedRefreshCost::Heavy);
        $open = new OpenOwedRefreshes([new OpenOwedRefresh($refresh, [2 => 'TV']), new OpenOwedRefresh($refresh, [3 => 'Anime'])], [2, 3]);

        $issues = $this->check(Result::successWithObject($open))->issues();

        self::assertCount(1, $issues);
        self::assertSame(OwedRefreshHealthCheck::KEY, $issues[0]->key);
        self::assertSame(HealthSeverity::Warning, $issues[0]->severity);
        self::assertSame('Refreshes are suggested after an upgrade', $issues[0]->title);
        self::assertSame(
            'An upgrade of Tabularr or of a connected service left data that a scan fills in. The ' . NameMark::of(SettingsPath::Libraries->value) . ' page says'
            . NameMark::fromStars(' what each refresh is for, with a *Run* button that starts it and a *Dismiss* button for a refresh whose data you do not need.'),
            $issues[0]->message,
        );
        self::assertFalse($issues[0]->dismissable);
        self::assertSame('/settings/libraries', $issues[0]->actionUrl);
    }

    public function testNothingOwedRaisesNothing(): void
    {
        self::assertSame([], $this->check(Result::successWithObject(new OpenOwedRefreshes([], [1])))->issues());
    }

    /** A read that fails gives the muted row that says what could not be checked, so Status never says No problems detected. */
    public function testAFailedReadSaysTheRefreshesWereNotChecked(): void
    {
        self::assertNotChecked($this->check(Result::databaseFailure('no such table: notices'))->issues(), OwedRefreshHealthCheck::KEY);
    }

    /** @param Result<OpenOwedRefreshes> $open */
    private function check(Result $open): OwedRefreshHealthCheck
    {
        $reader = self::createStub(OwedRefreshReader::class);
        $reader->method('open')->willReturn($open);

        return new OwedRefreshHealthCheck($reader, new ResultHandler(self::createStub(LoggerInterface::class)));
    }
}
