<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\TrackEdit;

use App\Tasks\Execution\Models\TaskPreset;
use App\Tasks\TrackEdit\TrackPresetChain;
use PHPUnit\Framework\TestCase;

final class TrackPresetChainTest extends TestCase
{
    private const string TASK = 'c89a360c';

    public function testTheChainKeepsItsOrderAndNamesEachVersion(): void
    {
        $unsaved = ['version' => 2, 'audio' => ['names' => ['mode' => 'clear']]];
        $modified = ['version' => 2, 'text' => ['names' => ['mode' => 'clear']]];
        $chain = TrackPresetChain::fromRequest([
            ['id' => 9],
            ['id' => 0, 'recipe' => $unsaved],
            ['id' => '7', 'recipe' => $modified],
        ]);

        self::assertSame([9, 7], $chain->presetIds());
        $presets = $chain->presets([$this->preset(7, 'Anime'), $this->preset(9, 'English')], self::TASK);

        self::assertSame(['English', 'Unsaved Preset', 'Anime (Modified)'], array_map(static fn(TaskPreset $preset): string => $preset->presetName, $presets));
        self::assertSame([9, 0, 7], array_map(static fn(TaskPreset $preset): int => $preset->id, $presets));
        self::assertSame(['track_recipe' => ['version' => 2], 'skip_processed' => true], $presets[0]->options, 'A saved preset is applied as it is stored.');
        self::assertSame(['track_recipe' => $unsaved], $presets[1]->options);
        self::assertSame(['track_recipe' => $modified, 'skip_processed' => true], $presets[2]->options);
    }

    public function testAnEntryThatNamesNothingAndARepeatAreLeftOut(): void
    {
        $chain = TrackPresetChain::fromRequest([['id' => 0], ['id' => 'x'], 'junk', ['id' => 4], ['id' => 4, 'recipe' => ['version' => 2]]]);

        self::assertSame([['id' => 4, 'recipe' => null]], $chain->entries);
        self::assertSame([], TrackPresetChain::fromRequest('junk')->entries);
    }

    private function preset(int $id, string $name): TaskPreset
    {
        return new TaskPreset($id, $name, self::TASK, '', ['track_recipe' => ['version' => 2], 'skip_processed' => true], '', '', null, null);
    }
}
