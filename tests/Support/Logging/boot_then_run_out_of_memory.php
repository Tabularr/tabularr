<?php

declare(strict_types=1);

/**
 * Boots as every bin/ script does, registers a shutdown function that needs 4 MB, as the update's
 * record of the step that ran out does, then fills memory in small pieces until PHP stops the
 * process, so almost nothing is left when the shutdown functions run, for
 * {@see \Tests\Unit\Core\Logging\CliOutOfMemoryLeavesRoomTest}.
 */

require_once dirname(__DIR__, 3) . '/bin/_cli_bootstrap.php';

register_shutdown_function(static function (): void {
    $room = str_repeat('x', 4 * 1024 * 1024);
    fwrite(STDOUT, 'later handler ran with ' . strlen($room) . " bytes\n");
});

$chain = null;
for ($piece = 0; $piece < PHP_INT_MAX; $piece++) {
    $chain = [$chain, str_repeat('x', 48)];
}
