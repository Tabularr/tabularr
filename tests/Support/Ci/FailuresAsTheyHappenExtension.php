<?php

declare(strict_types=1);

namespace Tests\Support\Ci;

use PHPUnit\Event\Event;
use PHPUnit\Event\Test;
use PHPUnit\Event\TestRunner;
use PHPUnit\Event\Tracer\Tracer;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Writes the name and the message of each test that fails to a file, at the moment it fails.
 *
 * ParaTest prints a dot or a letter for each test and the names only once every test has ended, so a
 * job that GitHub ends at its limit names none of them. `.github/ci/php-tests.php` prints what this
 * file gains while the tests run. Every ParaTest worker writes to the same file, each failure in one
 * locked write.
 */
final class FailuresAsTheyHappenExtension implements Extension, Tracer
{
    /** The environment variable that names the file. Without it nothing is written. */
    public const string FILE = 'TABULARR_TEST_FAILURES_FILE';

    /** A message longer than this is cut, because ParaTest prints the whole of it at the end. */
    private const int LONGEST_MESSAGE = 1500;

    private string $file = '';

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        // Read once, because a test may change the environment.
        $this->file = (string) getenv(self::FILE);
        if ($this->file !== '') {
            $facade->registerTracer($this);
        }
    }

    public function trace(Event $event): void
    {
        match (true) {
            $event instanceof Test\Failed,
            $event instanceof Test\PreparationFailed => $this->write('FAILED', $event->test()->id(), $event->throwable()->message()),
            $event instanceof Test\Errored,
            $event instanceof Test\PreparationErrored => $this->write('ERROR', $event->test()->id(), $event->throwable()->message()),
            $event instanceof Test\BeforeFirstTestMethodErrored,
            $event instanceof Test\BeforeFirstTestMethodFailed,
            $event instanceof Test\AfterLastTestMethodErrored,
            $event instanceof Test\AfterLastTestMethodFailed => $this->write('ERROR', $event->testClassName(), $event->throwable()->message()),
            $event instanceof Test\ConsideredRisky => $this->write('RISKY', $event->test()->id(), $event->message()),
            $event instanceof Test\PhpunitErrorTriggered,
            $event instanceof Test\PhpunitWarningTriggered,
            $event instanceof Test\PhpunitNoticeTriggered,
            $event instanceof Test\PhpunitDeprecationTriggered => $this->write('WARNING', $event->test()->id(), $event->message()),
            $event instanceof Test\ErrorTriggered,
            $event instanceof Test\WarningTriggered,
            $event instanceof Test\NoticeTriggered,
            $event instanceof Test\PhpWarningTriggered,
            $event instanceof Test\PhpNoticeTriggered => $event->wasSuppressed()
                ? null
                : $this->write('WARNING', $event->test()->id(), $event->message() . "\n" . $event->file() . ':' . $event->line()),
            $event instanceof TestRunner\WarningTriggered,
            $event instanceof TestRunner\ErrorTriggered,
            $event instanceof TestRunner\NoticeTriggered,
            $event instanceof TestRunner\DeprecationTriggered => $this->write('WARNING', 'the test runner', $event->message()),
            default => null,
        };
    }

    private function write(string $what, string $test, string $message): void
    {
        $message = trim($message);
        if (strlen($message) > self::LONGEST_MESSAGE) {
            $message = mb_strcut($message, 0, self::LONGEST_MESSAGE) . ' [...]';
        }
        file_put_contents($this->file, "\n$what $test\n$message\n", FILE_APPEND | LOCK_EX);
    }
}
