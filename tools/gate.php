<?php

declare(strict_types=1);

/**
 * The merge gate's one command. docs/MERGE_GATES.md describes it.
 *
 * It runs the gate's code as the target branch's commit holds it, unpacked once under the shared
 * Git directory. So a branch cut weeks ago lands with today's gate, an edit in the main checkout
 * changes no landing, and a landing that moves the branch does not change its own code.
 * `--here` runs this checkout's own code instead, which the gate's tests use and which a landing
 * takes only until the target branch has a gate.
 */
(static function (array $args): void {
    $tree = dirname(__DIR__);
    $here = in_array('--here', $args, true);
    $args = array_values(array_filter($args, static fn(string $arg): bool => $arg !== '--here'));
    foreach ($args as $index => $arg) {
        if (str_starts_with($arg, '--repo=')) {
            $tree = substr($arg, 7);
            unset($args[$index]);
        }
    }
    require_once __DIR__ . '/gate/load.php';
    $code = __DIR__ . '/gate';
    if (!$here) {
        try {
            $code = GateCode::unpacked($tree) ?? $code;
        } catch (GateRefusal $refusal) {
            fwrite(STDERR, 'gate: ' . $refusal->getMessage() . "\n");
            exit($refusal->exit);
        }
    }
    if ($code === __DIR__ . '/gate') {
        exit(GateCommands::main(array_values($args), str_replace('\\', '/', $tree)));
    }
    // A child, because this process already holds the classes of its own checkout.
    $process = proc_open([PHP_BINARY, $code . '/main.php', str_replace('\\', '/', $tree), ...array_values($args)], [STDIN, STDOUT, STDERR], $pipes);
    exit(is_resource($process) ? proc_close($process) : 3);
})(array_slice($argv, 1));
