<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Flagged: hardcodes '/tasks' as a Mercure topic instead of using
 * MercureTopics::tasks().
 */
final class HardcodedTasksTopic
{
    public function publish(): void
    {
        $topic = '/tasks';
        // publish $topic ...
    }
}

/**
 * Flagged: hardcodes '/mem' instead of using MercureTopics::mem().
 */
final class HardcodedMemTopic
{
    public function subscribeUrl(): string
    {
        $topic = '/mem';
        return '/.well-known/mercure?topic=' . $topic;
    }
}

/**
 * Flagged: hardcodes the '/tasks/' prefix. Used directly in a
 * string concatenation instead of MercureTopics::task($jobId).
 */
final class HardcodedTaskKeyTopic
{
    public function getTopic(int $jobId): string
    {
        return '/tasks/' . $jobId;
    }
}

/**
 * Flagged: hardcodes '/media/scan/abc123' (prefix match), a retired
 * topic that no MercureTopics method names.
 */
final class HardcodedScanTopic
{
    public function getTopic(): string
    {
        return '/media/scan/abc123';
    }
}

/**
 * Flagged: hardcodes '/tasks/42/files' (prefix match) instead of
 * MercureTopics::taskFiles(42).
 */
final class HardcodedTaskFilesTopic
{
    public function getTopic(): string
    {
        return '/tasks/42/files';
    }
}

/**
 * Flagged: hardcodes the retired '/media/scan/' prefix in a string
 * concatenation. Scan row events go to MercureTopics::mediaRows().
 */
final class HardcodedScanPrefix
{
    public function getTopic(string $id): string
    {
        return '/media/scan/' . $id;
    }
}

/**
 * NOT flagged: unrelated string literal. Not a Mercure topic.
 */
final class UnrelatedString
{
    public function getPath(): string
    {
        return '/some/other/path';
    }
}

/**
 * NOT flagged: '/tasks' and '/mem' used inside the allowlisted
 * topic registry class.
 */
final class AllowedMercureTopics
{
    public static function tasks(): string
    {
        return '/tasks';
    }

    public static function mem(): string
    {
        return '/mem';
    }

    public static function task(int $jobId): string
    {
        return '/tasks/' . $jobId;
    }

    public static function scan(string $id): string
    {
        return '/media/scan/' . $id;
    }

    public static function taskFiles(int $jobId): string
    {
        return '/tasks/' . $jobId . '/files';
    }
}
