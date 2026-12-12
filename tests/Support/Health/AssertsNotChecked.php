<?php

declare(strict_types=1);

namespace Tests\Support\Health;

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use PHPUnit\Framework\Assert;

/**
 * The assertion that a health check whose own read failed answers with the one muted row of
 * {@see HealthIssue::notChecked()}, which keeps Settings, Status from saying that no problem was
 * detected, rather than with an empty list.
 */
trait AssertsNotChecked
{
    /**
     * @param list<HealthIssue> $issues What the check returned.
     * @param string            $key    The key of the check's fault row.
     */
    private static function assertNotChecked(array $issues, string $key): void
    {
        Assert::assertCount(1, $issues, 'A check that could not read what it looks at says so in one row.');
        Assert::assertSame($key . '.not_checked', $issues[0]->key);
        Assert::assertSame(HealthSeverity::NotChecked, $issues[0]->severity);
        Assert::assertStringStartsWith('Could not check ', $issues[0]->title);
        Assert::assertStringStartsWith('Tabularr could not read ', $issues[0]->message);
        Assert::assertSame('/settings/events', $issues[0]->actionUrl);
        Assert::assertFalse($issues[0]->dismissable, 'The row goes away by itself once the read works again.');
    }
}
