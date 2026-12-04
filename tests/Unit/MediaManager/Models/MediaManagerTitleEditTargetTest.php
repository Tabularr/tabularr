<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleEditTarget;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleEditTargetTest extends TestCase
{
    public function testFromRowReadsTheRowAndSortsTheTagIdsAsStrings(): void
    {
        $target = MediaManagerTitleEditTarget::fromRow([
            'media_title_id'  => '10',
            'connection_id'   => 1,
            'connection_name' => 'Sonarr Main',
            'type'            => 'sonarr',
            'remote_id'       => 101,
            'tags_json'       => '[44,3,44]',
            'title_path'      => '/tv/Show',
        ]);

        self::assertSame(10, $target->mediaTitleId);
        self::assertSame(1, $target->connectionId);
        self::assertSame('Sonarr Main', $target->connectionName);
        self::assertSame('sonarr', $target->type);
        self::assertSame('101', $target->remoteId);
        self::assertSame(['3', '44'], $target->tagIds);
        self::assertSame('/tv/Show', $target->titlePath);
    }

    public function testATagsColumnThatIsEmptyOrNotJsonReadsAsNoTags(): void
    {
        self::assertSame([], MediaManagerTitleEditTarget::fromRow(['tags_json' => null])->tagIds);
        self::assertSame([], MediaManagerTitleEditTarget::fromRow(['tags_json' => 'not json'])->tagIds);
    }

    public function testTheRefCarriesTheConnectionTypeItemIdAndTitleFolder(): void
    {
        $ref = (new MediaManagerTitleEditTarget(10, 3, 'Radarr', 'radarr', '301', [], '/movies/Film'))->ref();

        self::assertSame([3, 'radarr', '301', '/movies/Film'], [$ref->connectionId, $ref->type, $ref->remoteId, $ref->titlePath]);
    }
}
