<?php

declare(strict_types=1);

// Not flagged: the composition root names the adapters it wires.

namespace App\Kernel;

use App\Connections\Servarr\ServarrModule;

final class Wiring
{
    public const array MODULES = [ServarrModule::class];
}
