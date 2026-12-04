<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution\Models;

use App\Tasks\Execution\Models\JobLifecycle;
use PHPUnit\Framework\TestCase;

/** Keeps lifecycle labels stable and the dashboard's JavaScript copy in agreement. */
final class JobLifecycleLabelTest extends TestCase
{
    private const array LABELS = [
        'queued' => 'Queued',
        'starting' => 'Starting',
        'running' => 'Running',
        'cancel_requested' => 'Cancel requested',
        'completed' => 'Completed',
        'completed_with_errors' => 'Completed with errors',
        'failed' => 'Failed',
        'canceled' => 'Canceled',
    ];

    public function testEveryLifecycleHasTheExistingLabel(): void
    {
        $actual = [];
        foreach (JobLifecycle::cases() as $status) {
            $actual[$status->value] = $status->label();
        }
        self::assertSame(self::LABELS, $actual);
    }

    public function testJavaScriptLabelsMatchEveryLifecycle(): void
    {
        $script = file_get_contents(dirname(__DIR__, 5) . '/web/assets/js/app/task-activity-refresh.js');
        self::assertIsString($script);
        $labels = self::parseLabels($script);
        $expected = [];
        foreach (JobLifecycle::cases() as $status) {
            $expected[$status->value] = $status->label();
        }
        self::assertCount(count(JobLifecycle::cases()), $labels);
        self::assertEquals($expected, $labels);
    }

    public function testParityParserDetectsAChangedLabel(): void
    {
        $script = file_get_contents(dirname(__DIR__, 5) . '/web/assets/js/app/task-activity-refresh.js');
        self::assertIsString($script);
        self::assertNotSame(self::parseLabels($script), self::parseLabels(str_replace('queued: "Queued"', 'queued: "Waiting"', $script)));
    }

    /** @return array<string, string> */
    private static function parseLabels(string $script): array
    {
        if (preg_match('/const STATUS_LABELS = \{([^}]+)\};/s', $script, $map) !== 1) {
            self::fail('The activity refresher must declare STATUS_LABELS.');
        }
        preg_match_all('/\b([a-z_]+):\s*"([^"\\\\]*)"\s*,?/', $map[1], $pairs, PREG_SET_ORDER);
        $labels = [];
        foreach ($pairs as $pair) {
            self::assertArrayNotHasKey($pair[1], $labels);
            $labels[$pair[1]] = $pair[2];
        }
        self::assertCount(8, $labels);

        return $labels;
    }
}
