<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleEditOutcome;
use App\MediaManager\Models\MediaManagerTitleFieldOption;
use App\MediaManager\Models\MediaManagerTitleRefusal;
use App\MediaManager\Models\MediaManagerTitleSaveResult;
use App\MediaManager\Models\MediaManagerTitleState;
use App\MediaManager\Models\MediaManagerTitleTagChange;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleSaveResultTest extends TestCase
{
    public function testAnAcceptedSaveCarriesTheKeptRefusedAndChangedTags(): void
    {
        $tag = new MediaManagerTitleFieldOption('44', 'anime');
        $outcome = MediaManagerTitleEditOutcome::accepted(
            'Sonarr Main',
            ['monitored'],
            [new MediaManagerTitleRefusal('seasonType', 'Episode order', 'official', 'Aired order')],
            [$tag],
            [],
            new MediaManagerTitleState(true, 'HD', null, null, null, 'daily', ['44']),
            false,
            ['monitored' => true, 'seasonType' => 'official'],
        );

        $array = (new MediaManagerTitleSaveResult(10, 1, $outcome, [new MediaManagerTitleTagChange($tag, true, ['Anime titles'])]))->toArray();

        self::assertSame([
            'media_title_id'  => 10,
            'connection_id'   => 1,
            'connection_name' => 'Sonarr Main',
            'accepted'        => true,
            'kept_everything' => false,
            'refresh_settled' => false,
            'kept'            => ['monitored'],
            'refused'         => [['key' => 'seasonType', 'label' => 'Episode order', 'value' => 'official', 'value_label' => 'Aired order']],
            'tag_changes'     => [['id' => '44', 'label' => 'anime', 'change' => 'added', 'rules' => ['Anime titles']]],
            'field_errors'    => [],
            'values'          => ['monitored' => true, 'seasonType' => 'official'],
        ], $array);
    }

    public function testARefusedSaveCarriesOnlyTheFieldErrors(): void
    {
        $outcome = MediaManagerTitleEditOutcome::rejected('Radarr', ['' => ['Radarr refused the Save.']]);

        $array = (new MediaManagerTitleSaveResult(10, 3, $outcome, []))->toArray();

        self::assertFalse($array['accepted']);
        self::assertFalse($array['kept_everything']);
        self::assertSame([], $array['kept']);
        self::assertSame(['' => ['Radarr refused the Save.']], $array['field_errors']);
        self::assertSame([], $array['values']);
    }
}
