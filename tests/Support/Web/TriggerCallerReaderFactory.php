<?php

declare(strict_types=1);

namespace Tests\Support\Web;

use App\Config\Config;
use App\Core\Net\ThisMachineNames;
use App\Web\Security\AuthPolicyFactory;
use App\Web\Security\LoopbackRelay;
use App\Web\Security\TriggerCallerReader;
use Tests\Support\Clock\SettableMonotonicClock;

/** A real {@see TriggerCallerReader} on a machine whose one other address is {@see OWN_ADDRESS}. */
final class TriggerCallerReaderFactory
{
    /** The public address of the machine the reader runs on. */
    public const string OWN_ADDRESS = '198.51.100.7';

    public static function create(Config $config): TriggerCallerReader
    {
        $names = new ThisMachineNames(new SettableMonotonicClock(), static fn(): array => ['nas', self::OWN_ADDRESS]);

        return new TriggerCallerReader(new AuthPolicyFactory($config), $config, new LoopbackRelay($names, $config, false), $names);
    }
}
