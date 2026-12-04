<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

/**
 * Flagged: hand-built Mercure event payload with 'event_type' key at a
 * call site. Should use a typed event factory instead.
 */
final class InlineTaskProgressPayload
{
    public function publish(int $jobId, string $status): array
    {
        return [
            'version'    => 1,
            'event_type' => 'task.progress',
            'task_job_id' => $jobId,
            'status'     => $status,
            'timestamp'  => date(DATE_ATOM),
        ];
    }
}

/**
 * Flagged: inline file-updated payload with 'event_type' key.
 */
final class InlineFileUpdatedPayload
{
    public function publish(int $mediaFileId): array
    {
        return [
            'version'       => 1,
            'event_type'    => 'file.updated',
            'media_file_id' => $mediaFileId,
            'timestamp'     => date(DATE_ATOM),
        ];
    }
}

/**
 * Flagged: minimal payload with only 'event_type' (no 'version').
 */
final class InlineMinimalPayload
{
    public function publish(string $currentMb): array
    {
        return [
            'event_type' => 'mem.summary',
            'current_mb' => $currentMb,
        ];
    }
}

/**
 * NOT flagged: array has 'version' but no 'event_type' key. This is a
 * settings export payload, not a Mercure event.
 */
final class SettingsExportPayload
{
    public function export(): array
    {
        return [
            'version'     => 1,
            'exported_at' => gmdate(DATE_ATOM),
            'settings'    => [],
            'presets'     => [],
        ];
    }
}

/**
 * NOT flagged: unrelated array with no 'event_type' key.
 */
final class UnrelatedArray
{
    public function getConfig(): array
    {
        return [
            'enabled' => true,
            'timeout' => 30,
        ];
    }
}

/**
 * NOT flagged: array with 'event_type' key inside the allowlisted
 * Events namespace prefix (simulates a typed event factory).
 */
final class AllowedEventFactory
{
    public function toArray(): array
    {
        return [
            'version'    => 1,
            'event_type' => 'task.progress',
            'task_job_id' => 42,
        ];
    }
}
