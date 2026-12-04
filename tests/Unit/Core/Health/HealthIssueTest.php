<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Health;

use App\Core\Health\HealthIssue;
use App\Core\Health\HealthSeverity;
use App\Tasks\Execution\FailedTaskHealthCheck;
use PHPUnit\Framework\TestCase;

/**
 * Constructor defaults keep every existing positional call site sticky: no
 * dismiss button, fingerprint ignored.
 */
final class HealthIssueTest extends TestCase
{
    public function testPositionalConstructorStaysStickyWithEmptyFingerprint(): void
    {
        $issue = new HealthIssue(
            'tool.ffmpeg',
            HealthSeverity::Warning,
            'FFmpeg was not found',
            'Conversions will fail until it is installed.',
            '/settings/tools',
            'Install FFmpeg',
        );

        self::assertFalse($issue->dismissable);
        self::assertSame('', $issue->fingerprint);
        self::assertTrue($issue->hasAction());
    }

    /**
     * An issue points somewhere only when it has BOTH halves of a link.
     *
     * A URL with no label renders a button with no text, and a label with no URL renders
     * one that goes nowhere. Either is worse than the plain row the check falls back to,
     * because a health issue the user cannot act on is one they click and then have to
     * work out for themselves.
     *
     * @return iterable<string, array{string, string, bool}>
     */
    public static function actionHalves(): iterable
    {
        yield 'both halves' => ['/settings/trash', 'Open trash settings', true];
        yield 'a url with no label' => ['/settings/trash', '', false];
        yield 'a label with no url' => ['', 'Open trash settings', false];
        yield 'neither' => ['', '', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('actionHalves')]
    public function testAnIssueHasAnActionOnlyWhenBothHalvesArePresent(
        string $url,
        string $label,
        bool $expected,
    ): void {
        $issue = new HealthIssue(
            key: 'trash.size',
            severity: HealthSeverity::Warning,
            title: 'Trash is large',
            message: 'It is large.',
            actionUrl: $url,
            actionLabel: $label,
        );

        self::assertSame($expected, $issue->hasAction());
    }

    public function testDismissableFlagAndFingerprintAreStored(): void
    {
        $issue = new HealthIssue(
            key: 'task.failures',
            severity: HealthSeverity::Warning,
            title: 'A task failed',
            message: 'Subtitle Cleaner: ffmpeg missing',
            actionUrl: FailedTaskHealthCheck::DASHBOARD_PATH,
            actionLabel: 'Show errors',
            dismissable: true,
            fingerprint: '101',
        );

        self::assertTrue($issue->dismissable);
        self::assertSame('101', $issue->fingerprint);
    }
}
