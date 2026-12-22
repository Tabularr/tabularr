<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Scanner;

use App\Connections\Registry\ConnectionRole;
use App\Library\Scanner\MediaManagerQuickSyncRunner;
use App\Library\Scanner\NewTitleReads;
use App\Library\Scanner\ScanFence;
use App\Library\Scanner\ScanPaths;
use App\MetadataProvider\MetadataProviderScanPhases;
use App\MetadataProvider\Models\MetadataProviderPassKind;
use PHPUnit\Framework\TestCase;

/**
 * A title folder no scan has read is read as a library scan reads a title it finds: the media
 * manager's quick sync of the folder first, because the providers match by the ids it gives, then
 * each metadata provider's pass over the titles a scan found, inside the folder alone.
 */
final class NewTitleReadsTest extends TestCase
{
    public function testTheFolderIsReadAsAScanReadsATitleItFinds(): void
    {
        $asked = [];
        $managers = self::createStub(MediaManagerQuickSyncRunner::class);
        $managers->method('run')->willReturnCallback(static function (?string $folder) use (&$asked): void {
            $asked[] = 'media managers ' . $folder;
        });
        $providers = self::createStub(MetadataProviderScanPhases::class);
        $providers->method('run')->willReturnCallback(static function (string $type, MetadataProviderPassKind $kind, ScanPaths $paths, ScanFence $fence) use (&$asked): array {
            $asked[] = $type . ' ' . $kind->value . ' ' . implode(',', $paths->paths) . ' fenced to ' . implode(',', $fence->paths() ?? ['everything']);

            return [];
        });

        (new NewTitleReads($managers, $providers))->read('/media/Series/Some Show');

        self::assertSame([
            'media managers /media/Series/Some Show',
            ...array_map(static fn(string $type): string => $type . ' changed /media/Series/Some Show fenced to /media/Series/Some Show', ConnectionRole::MetadataProvider->types()),
        ], $asked);
    }
}
