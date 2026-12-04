<?php

declare(strict_types=1);

namespace Tests\Support\Presets;

use PHPUnit\Framework\Assert;

/**
 * Another request of the preset website at the same moment, as a process of its own with statements of
 * its own. It holds what it locked while the test's own request waits for it.
 */
final readonly class OtherRequest
{
    /**
     * @param resource $process
     * @param resource $output
     */
    private function __construct(
        private mixed $process,
        private mixed $output,
    ) {}

    /**
     * Runs statements in one transaction and answers once they ran. The others run a little later, and
     * the transaction ends with them.
     *
     * @param list<string> $first
     * @param list<string> $then
     */
    public static function holding(array $first, array $then = [], int $milliseconds = 1_200): self
    {
        return self::start(['first' => $first, 'then' => $then, 'wait' => $milliseconds]);
    }

    /**
     * Shuts the gate a test put in front of a table, runs the changes a little later on a connection of their own and
     * commits them, and then opens the gate. The test's request reads what it reads before that table at once, waits
     * at the gate, and reads the rest after the changes. A lock on the table itself would not do, because a change of
     * a row that the table refers to waits for that table too.
     *
     * @param list<string> $changes
     */
    public static function changingWhileTheGateIsShut(string $gate, array $changes, int $milliseconds = 1_200): self
    {
        return self::start(['gate' => $gate, 'then' => $changes, 'wait' => $milliseconds]);
    }

    /**
     * @param array{first?: list<string>, gate?: string, then: list<string>, wait: int} $work
     */
    private static function start(array $work): self
    {
        $work    = base64_encode(json_encode($work, JSON_THROW_ON_ERROR));
        $module  = in_array('pdo_mysql', array_map(strtolower(...), self::plainModules()), true) ? [] : ['-d', 'extension=pdo_mysql'];
        $process = proc_open([PHP_BINARY, ...$module, __DIR__ . '/other-request.php', $work], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes);
        Assert::assertIsResource($process);
        Assert::assertSame("holds\n", fgets($pipes[1]), 'The other request did not start.');

        return new self($process, $pipes[1]);
    }

    /** Waits until it is over. */
    public function end(): void
    {
        Assert::assertSame("done\n", fgets($this->output), 'The other request did not end well.');
        proc_close($this->process);
    }

    /**
     * What PHP has without the options this run was given.
     *
     * @return list<string>
     */
    private static function plainModules(): array
    {
        exec('"' . PHP_BINARY . '" -m', $modules);

        return array_values(array_filter($modules, is_string(...)));
    }
}
