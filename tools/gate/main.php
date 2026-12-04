<?php

declare(strict_types=1);

/** Runs the unpacked gate for `tools/gate.php`, which names the checkout it was started in. */
require __DIR__ . '/load.php';

exit(GateCommands::main(array_slice($argv, 2), $argv[1]));
