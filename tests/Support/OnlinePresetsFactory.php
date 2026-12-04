<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Config\Config;
use App\Core\Http\HttpClient;
use App\Core\Utils\ResultHandler;
use App\MediaTable\OnlinePresets\OnlinePresetClient;
use App\MediaTable\OnlinePresets\OnlinePresetListStore;
use App\MediaTable\OnlinePresets\OnlinePresets;
use App\MediaTable\OnlinePresets\OnlinePresetTurn;
use Tests\Support\Logging\SpyLogger;

/**
 * Online Presets over a scripted website, a data root of the test's, and a switch the test turns.
 */
final class OnlinePresetsFactory
{
    /**
     * @param Config $config Where the list is kept. A stub that names no folder keeps none.
     * @param string $lock The turn's lock file, or empty for a turn that everyone has.
     */
    public static function of(HttpClient $http, Config $config, OnlinePresetSwitch $switch = new OnlinePresetSwitch(), string $lock = ''): OnlinePresets
    {
        $logger = new SpyLogger();

        return new OnlinePresets(new OnlinePresetClient($http), new OnlinePresetListStore($config, $logger), new OnlinePresetTurn($lock), $switch, new ResultHandler($logger));
    }
}
