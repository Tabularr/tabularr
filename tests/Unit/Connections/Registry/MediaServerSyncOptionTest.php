<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\MediaServerSyncOption;
use App\Core\Utils\NameMark;
use App\MediaServer\Sync\MediaServerSyncRequest;
use PHPUnit\Framework\TestCase;

/** Each Sync option is a checkbox keyed by its value and worded for the server it syncs. */
final class MediaServerSyncOptionTest extends TestCase
{
    public function testTheFileChecksNameTheServerThatChecks(): void
    {
        self::assertSame([
            'key' => 'check_files',
            'type' => 'checkbox',
            'label' => 'Check Files on Disk',
            'description' => NameMark::fromStars('Jellyfin checks the file of each item on disk, which fills the File Exists and File Accessible columns of its *File* group. This takes longer.'),
        ], MediaServerSyncOption::CheckFiles->schemaRow('Jellyfin'));
        self::assertSame('file checks', MediaServerSyncOption::CheckFiles->progressPhrase());
    }

    public function testTheEpisodeDetailsReadTheSameForEveryServer(): void
    {
        self::assertSame(MediaServerSyncOption::EnrichLeaves->schemaRow('Plex'), MediaServerSyncOption::EnrichLeaves->schemaRow('Emby'));
        self::assertSame('enrich_leaves', MediaServerSyncOption::EnrichLeaves->schemaRow('Plex')['key']);
        self::assertSame('per-episode detail', MediaServerSyncOption::EnrichLeaves->progressPhrase());
    }

    /** Each option names a request field, so a declared option always has a field to fill. */
    public function testEachOptionNamesARequestField(): void
    {
        foreach (MediaServerSyncOption::cases() as $option) {
            $field = lcfirst(str_replace('_', '', ucwords($option->value, '_')));
            self::assertTrue(property_exists(MediaServerSyncRequest::class, $field), $option->name . ' names no request field ' . $field);
        }
    }
}
