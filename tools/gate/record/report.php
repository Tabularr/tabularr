<?php

declare(strict_types=1);

use PHPUnit\Event\Event;
use PHPUnit\Event\Test as TestEvent;
use PHPUnit\Event\TestRunner as RunnerEvent;
use PHPUnit\Event\TestSuite as SuiteEvent;
use PHPUnit\Event\Tracer\Tracer;
use PHPUnit\Runner\Extension\Extension;
use PHPUnit\Runner\Extension\Facade;
use PHPUnit\Runner\Extension\ParameterCollection;
use PHPUnit\TextUI\Configuration\Configuration;

/**
 * Writes what a PHPUnit process does as it does it, one JSON line each, for the gate to read.
 *
 * A JUnit log is written at the end and holds no warning, so a process that died or failed on a
 * warning would name nothing. The lines are `["s", test]` started, `["e", test]` ended,
 * `["k", test]` skipped, `["x", test or class, kind, message]` a defect, `["c", file, seconds]` a
 * class, `["g", file]` a class that skipped whole, and `["z"]` every test ran. `prepend.php` loads
 * this file into a process the gate starts.
 */
final class GateReport implements Extension, Tracer
{
    /** @var resource|null */
    private $file;

    /** @var array<string,float> */
    private array $classes = [];

    public function bootstrap(Configuration $configuration, Facade $facade, ParameterCollection $parameters): void
    {
        $path = defined('GATE_REPORT_FILE') ? GATE_REPORT_FILE : null;
        $file = is_string($path) ? fopen($path, 'w') : false;
        if ($file !== false) {
            $this->file = $file;
            $facade->registerTracer($this);
        }
    }

    public function trace(Event $event): void
    {
        match (true) {
            $event instanceof TestEvent\PreparationStarted => $this->line('s', $event->test()->id()),
            $event instanceof TestEvent\Finished => $this->line('e', $event->test()->id()),
            $event instanceof TestEvent\Skipped => $this->line('k', $event->test()->id()),
            $event instanceof TestEvent\Failed,
            $event instanceof TestEvent\Errored,
            $event instanceof TestEvent\PreparationErrored,
            $event instanceof TestEvent\PreparationFailed => $this->line('x', $event->test()->id(), 'failed', $event->throwable()->asString()),
            $event instanceof TestEvent\MarkedIncomplete => $this->line('x', $event->test()->id(), 'incomplete', $event->throwable()->asString()),
            $event instanceof TestEvent\BeforeFirstTestMethodErrored,
            $event instanceof TestEvent\BeforeFirstTestMethodFailed,
            $event instanceof TestEvent\AfterLastTestMethodErrored,
            $event instanceof TestEvent\AfterLastTestMethodFailed => $this->line('x', $event->testClassName(), 'failed', $event->throwable()->asString()),
            $event instanceof TestEvent\ConsideredRisky,
            $event instanceof TestEvent\PhpunitErrorTriggered,
            $event instanceof TestEvent\PhpunitWarningTriggered,
            $event instanceof TestEvent\PhpunitNoticeTriggered,
            $event instanceof TestEvent\PhpunitDeprecationTriggered => $this->line('x', $event->test()->id(), 'issue', $event->message()),
            $event instanceof TestEvent\WarningTriggered,
            $event instanceof TestEvent\NoticeTriggered,
            $event instanceof TestEvent\ErrorTriggered,
            $event instanceof TestEvent\DeprecationTriggered,
            $event instanceof TestEvent\PhpWarningTriggered,
            $event instanceof TestEvent\PhpNoticeTriggered,
            $event instanceof TestEvent\PhpDeprecationTriggered => $event->wasSuppressed()
                ? null
                : $this->line('x', $event->test()->id(), 'issue', $event->message() . "\n" . $event->file() . ':' . $event->line()),
            $event instanceof RunnerEvent\WarningTriggered,
            $event instanceof RunnerEvent\ErrorTriggered,
            $event instanceof RunnerEvent\NoticeTriggered,
            $event instanceof RunnerEvent\DeprecationTriggered => $this->line('x', '', 'issue', $event->asString()),
            $event instanceof SuiteEvent\Started => $this->suite($event->testSuite(), true),
            $event instanceof SuiteEvent\Finished => $this->suite($event->testSuite(), false),
            $event instanceof SuiteEvent\Skipped => $event->testSuite() instanceof \PHPUnit\Event\TestSuite\TestSuiteForTestClass ? $this->line('g', $event->testSuite()->file()) : null,
            $event instanceof RunnerEvent\ExecutionFinished => $this->line('z'),
            default => null,
        };
    }

    private function suite(\PHPUnit\Event\TestSuite\TestSuite $suite, bool $started): void
    {
        if (!$suite instanceof \PHPUnit\Event\TestSuite\TestSuiteForTestClass) {
            return;
        }
        $file = $suite->file();
        if ($started) {
            $this->classes[$file] = microtime(true);
        } elseif (isset($this->classes[$file])) {
            $this->line('c', $file, round(microtime(true) - $this->classes[$file], 3));
        }
    }

    private function line(mixed ...$values): void
    {
        if ($this->file !== null) {
            fwrite($this->file, json_encode($values, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
        }
    }
}
