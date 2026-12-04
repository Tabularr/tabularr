<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Marks a class a script task may name, with the reason a script author needs it.
 *
 * The marked classes are the public set. `ScriptTaskFileShape` refuses a script that names
 * any other class of the app, and `ScriptTaskApiInventoryTest` holds the set to its list. A
 * script never names this attribute. It sits in the lowest layer, so every layer may carry it.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ScriptTaskApi
{
    /** @param string $reason Why a script author needs the class, in one sentence. */
    public function __construct(public readonly string $reason) {}
}
