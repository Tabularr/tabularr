<?php

declare(strict_types=1);

namespace Tests\Support\Environment;

/**
 * The environment variables of this process at one moment, which can be put back.
 *
 * `putenv()` changes the whole process and PHPUnit puts back only the superglobals, so a variable
 * a test leaves behind reaches every later class in the same process. The gate runs more than a
 * hundred classes in one process, and a leftover `TASK_ID` made the tests of Accept in Staged
 * Files fail there and pass alone.
 */
final class EnvironmentSnapshot
{
    /** @param array<array-key, string> $variables */
    private function __construct(private readonly array $variables) {}

    public static function take(): self
    {
        return new self(getenv());
    }

    /** Sets every variable that changed back to the value it had, and removes every new one. */
    public function putBack(): void
    {
        $now = getenv();
        if ($now === $this->variables) {
            return;
        }
        foreach (array_diff_key($now, $this->variables) as $name => $_) {
            putenv((string) $name);
        }
        foreach ($this->variables as $name => $value) {
            if (($now[$name] ?? null) !== $value) {
                putenv($name . '=' . $value);
            }
        }
    }
}
