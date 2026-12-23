<?php

declare(strict_types=1);

namespace Tests\Support\Environment;

use App\Core\Utils\ProcessUtils;
use ReflectionProperty;

/** The snapshots of the suites and the test that run now, the innermost last. */
final class EnvironmentGuard
{
    /** @var list<EnvironmentSnapshot> */
    private array $snapshots = [];

    /**
     * The app looks for bash and setsid once in a process and keeps the answer, so a test that asked
     * under a PATH of its own left "there is none" to every later one, whose tools then kept the
     * files that only bash can close. Such an answer is asked again.
     */
    public function begins(): void
    {
        $this->snapshots[] = EnvironmentSnapshot::take();
        foreach (['bashPath', 'setsidPath'] as $kept) {
            $answer = new ReflectionProperty(ProcessUtils::class, $kept);
            if ($answer->getValue() === '') {
                $answer->setValue(null, null);
            }
        }
    }

    public function ends(): void
    {
        array_pop($this->snapshots)?->putBack();
    }
}
