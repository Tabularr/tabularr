<?php

declare(strict_types=1);

namespace App\MediaManager;

use App\Connections\Registry\ConnectionPort;

/** Reads completed imports and renames, and files reported missing, from a media manager's webhook payload. */
interface MediaManagerWebhookReader extends ConnectionPort
{
    /**
     * @param array<string, mixed> $body
     * @return list<string>
     */
    public function filePaths(string $type, array $body): array;

    /**
     * The files the payload reports missing from disk, each with its title folder.
     *
     * A media manager that rescans a moved title from its old path reports every file of the
     * title this way while each one is still on disk.
     *
     * @param array<string, mixed> $body
     * @return list<array{file: string, title: string}>
     */
    public function missingFiles(string $type, array $body): array;

    /**
     * @param array<string, mixed> $body
     * @return list<array{file: string, title: string, upgrade: string, id: string}>
     */
    public function upgrades(string $type, array $body): array;

    /** @return list<string> the event names to enable in the app's webhook settings */
    public function eventNames(string $type): array;

    /**
     * The event that reports a renamed file, which only a trigger that starts a library scan
     * checks besides {@see eventNames()}, or an empty string when the app sends none.
     */
    public function renameEventName(string $type): string;

    /**
     * The event that reports a file missing from disk, which {@see missingFiles()} reads, or an
     * empty string when the app sends none. Checking it is optional and unrelated to the task.
     */
    public function missingFileEventName(string $type): string;
}
