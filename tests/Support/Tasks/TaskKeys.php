<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\Assert;

/**
 * The keys of registered tasks, named by class, scan preset or media server type, so a test
 * spells no key.
 */
final class TaskKeys
{
    private static ?TaskRegistry $registry = null;

    /** The key of the one task a class runs. */
    public static function of(string $class): string
    {
        $key = self::registry()->keyFor($class);
        if ($key === '') {
            Assert::fail('No single task runs ' . $class . '.');
        }

        return $key;
    }

    /** The key of the scan-family task that runs a `ScanGates` preset. */
    public static function scan(string $preset): string
    {
        return self::registry()->forScanPreset($preset)?->getKey()
            ?? Assert::fail('No scan task runs the ' . $preset . ' preset.');
    }

    /** The key of a media server type's Sync task. */
    public static function sync(string $type): string
    {
        return self::registry()->forMediaServerSync($type)?->getKey()
            ?? Assert::fail('No Sync task serves ' . $type . '.');
    }

    private static function registry(): TaskRegistry
    {
        return self::$registry ??= new TaskRegistry();
    }
}
