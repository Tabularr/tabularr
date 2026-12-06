<?php

declare(strict_types=1);

namespace Tests\Support\Connections;

use App\MediaManager\MediaManagerWebhookReader;

/** Reads a test manager's payload with no Servarr fields. */
final class FakeMediaManagerWebhookReader implements MediaManagerWebhookReader
{
    public function types(): array
    {
        return ['melody'];
    }

    public function filePaths(string $type, array $body): array
    {
        return is_string($body['finishedFile'] ?? null) ? [$body['finishedFile']] : [];
    }

    public function missingFiles(string $type, array $body): array
    {
        return [];
    }

    public function upgrades(string $type, array $body): array
    {
        return [];
    }

    public function eventNames(string $type): array
    {
        return ['On Music Ready'];
    }

    public function renameEventName(string $type): string
    {
        return '';
    }

    public function missingFileEventName(string $type): string
    {
        return '';
    }
}
