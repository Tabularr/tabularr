<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Logging;

use App\Config\Cli\RunOptions;
use App\Config\Config;
use App\Core\Logging\LiveLogSink;
use App\Core\Logging\LoggerFactory;
use App\Core\Logging\LogThreshold;
use App\Core\Logging\ProcessLogRouter;
use App\Core\Logging\TaskLogCapture;
use App\Core\Net\AddressRedactor;
use PHPUnit\Framework\TestCase;
use Tests\Support\RunOptionsFactory;

/**
 * Threshold resolution for the three configurable channels. The events channel resolves
 * nothing. Its floor is a constant in Logger, covered by LoggerTest. - persisted
 * (files): default info → `minimum_log_level`; CLI flags do NOT apply. - capture (task
 * history): default info → `task_log_level`; neither `minimum_log_level` nor CLI flags
 * apply. - console: default info; CLI flags only (verbose<debug, silent trumps both);
 * `minimum_log_level` does NOT apply.
 */
final class LoggerFactoryTest extends TestCase
{
    /**
     * Bug 1 regression pin: the user keeps `minimum_log_level = debug` for the files,
     * but a flag-less terminal run must stay a clean Info console. Kills: re-coupling the
     * console channel to `minimum_log_level`.
     */
    public function testConfigDebugNoFlagsGivesDebugPersistedButInfoConsole(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['setting' => 'debug']), $this->makeRunOptions(['setting' => 'debug']), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Debug, $logger->getPersistedThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getConsoleThreshold());
    }

    /**
     * Sub-option (a): `--debug` raises only the console; the persisted channel stays at
     * the configured `info`. Kills: CLI flags leaking into the persisted channel.
     */
    public function testConfigInfoWithDebugFlagGivesDebugConsoleButInfoPersisted(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['setting' => 'info', 'isDebug' => true]), $this->makeRunOptions(['setting' => 'info', 'isDebug' => true]), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Debug, $logger->getConsoleThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getPersistedThreshold());
    }

    public function testDefaultsToInfoOnBothChannelsWithNoSettingOrFlags(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Info, $logger->getConsoleThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getPersistedThreshold());
    }

    //  console flag precedence (verbose < debug < silent)

    public function testConsoleVerboseFlagApplies(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['isLogReasoning' => true]), $this->makeRunOptions(['isLogReasoning' => true]), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();
        $this->assertSame(LogThreshold::Verbose, $logger->getConsoleThreshold());
    }

    public function testConsoleDebugWinsWhenBothDebugAndVerbose(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['isDebug' => true, 'isLogReasoning' => true]), $this->makeRunOptions(['isDebug' => true, 'isLogReasoning' => true]), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();
        $this->assertSame(LogThreshold::Debug, $logger->getConsoleThreshold());
    }

    public function testConsoleSilentTrumpsExplicitVerbosityFlags(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['isDebug' => true, 'isSilent' => true]), $this->makeRunOptions(['isDebug' => true, 'isSilent' => true]), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();
        $this->assertSame(LogThreshold::Silent, $logger->getConsoleThreshold());
    }

    /**
     * The console is never dragged quieter than Info by the configured level: with
     * `minimum_log_level = warning` and no flags, the console stays Info while the
     * persisted channel follows the config to Warning.
     */
    public function testConfigWarningNoFlagsGivesWarningPersistedButInfoConsole(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['setting' => 'warning']), $this->makeRunOptions(['setting' => 'warning']), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Warning, $logger->getPersistedThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getConsoleThreshold());
    }

    /** CLI flags never touch the persisted channel. It tracks `minimum_log_level` only. */
    public function testCliFlagsDoNotAffectThePersistedChannel(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['setting' => 'warning', 'isDebug' => true]), $this->makeRunOptions(['setting' => 'warning', 'isDebug' => true]), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Warning, $logger->getPersistedThreshold());
        $this->assertSame(LogThreshold::Debug, $logger->getConsoleThreshold());
    }

    //  capture channel (`task_log_level`)

    /**
     * The task_log_level split: `minimum_log_level = debug` fills the files with debug
     * but leaves the capture at its own configured default. The user's "dev-time
     * debug bloats tasks.db" pin. Kills: re-deriving capture from persisted.
     */
    public function testConfigDebugDoesNotDragTheCaptureChannelAlong(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['setting' => 'debug']), $this->makeRunOptions(['setting' => 'debug']), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Debug, $logger->getPersistedThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getCaptureThreshold());
    }

    /** `task_log_level = debug` lowers only the capture channel. */
    public function testTaskLogLevelResolvesTheCaptureChannelIndependently(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['taskSetting' => 'debug']), $this->makeRunOptions(['taskSetting' => 'debug']), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Debug, $logger->getCaptureThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getPersistedThreshold());
        $this->assertSame(LogThreshold::Info, $logger->getConsoleThreshold());
    }

    /** An unknown `task_log_level` falls back to Info instead of breaking the Logger. */
    public function testUnknownTaskLogLevelFallsBackToInfo(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['taskSetting' => 'bogus']), $this->makeRunOptions(['taskSetting' => 'bogus']), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Info, $logger->getCaptureThreshold());
    }

    /** CLI flags never touch the capture channel. It tracks `task_log_level` only. */
    public function testCliFlagsDoNotAffectTheCaptureChannel(): void
    {
        $logger = (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(['taskSetting' => 'warning', 'isDebug' => true]), $this->makeRunOptions(['taskSetting' => 'warning', 'isDebug' => true]), new TaskLogCapture(), new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();

        $this->assertSame(LogThreshold::Warning, $logger->getCaptureThreshold());
        $this->assertSame(LogThreshold::Debug, $logger->getConsoleThreshold());
    }

    /**
     *  The capture sink gets the SAME clock the Logger does, and it gets it here. This
     * factory is the only composition point that builds one, and the only thing guaranteed
     * to run before any task can log.
     *
     * Without the wiring {@see TaskLogCapture::appendJobLogEvent()} silently degrades to
     * an unstamped line, which is the exact shape the levelled variant exists to replace.
     * A second LogClock would be worse than none: two clocks resolve `general.timezone`
     * independently, so a settings change between them would interleave two offsets in
     * one file whose value is that its lines are in order.
     */
    public function testTheCaptureSinkIsGivenTheLoggersClock(): void
    {
        $capture = new TaskLogCapture();

        (new LoggerFactory(new \App\Core\Utils\SystemMonotonicClock(), $this->makeConfig(), $this->makeRunOptions(), $capture, new ProcessLogRouter(), new \App\Core\Events\EventBuffer(), new LiveLogSink(new \App\Core\Utils\SystemMonotonicClock(), sys_get_temp_dir() . '/live-log-test'), new AddressRedactor(), new \App\Core\Logging\RequestLogContext()))->create();
        $capture->appendJobLogEvent(\App\Core\Models\LogLevel::Info, 'a decision worth keeping');

        $this->assertMatchesRegularExpression(
            '/^\[INFO\] \d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3} [+-]\d{2}:\d{2}: a decision worth keeping$/',
            (string) $capture->flushJobLogBuffer(),
        );
    }

    /**
     * `minimum_log_level` and `task_log_level` are owned by config.json, so they are
     * stubbed through getMinimumLogLevel()/getTaskLogLevel(). The only readers. There
     * is deliberately no getStringSetting()/app_settings overlay for either.
     *
     * @param array{setting?: string, taskSetting?: string, isDebug?: bool, isLogReasoning?: bool, isSilent?: bool} $overrides
     */
    private function makeConfig(array $overrides = []): Config
    {
        $config = self::createStub(Config::class);
        $config->method('getLogFile')->willReturn(sys_get_temp_dir() . '/scripts-lf-test.log');
        $config->method('getMainLogFile')->willReturn(sys_get_temp_dir() . '/scripts-lf-app.log');
        $config->method('getLogDir')->willReturn(sys_get_temp_dir());
        $config->method('getScriptName')->willReturn('test');
        $config->method('getMinimumLogLevel')->willReturn($overrides['setting'] ?? 'info');
        $config->method('getTaskLogLevel')->willReturn($overrides['taskSetting'] ?? 'info');
        return $config;
    }

    /**
     * The run's half: the three console-verbosity flags, which live on RunOptions.
     *
     * @param array{setting?: string, taskSetting?: string, isDebug?: bool, isLogReasoning?: bool, isSilent?: bool} $overrides
     */
    private function makeRunOptions(array $overrides = []): RunOptions
    {
        return RunOptionsFactory::with([
            'log_reasoning' => $overrides['isLogReasoning'] ?? false,
            'debug'   => $overrides['isDebug'] ?? false,
            'silent'  => $overrides['isSilent'] ?? false,
        ]);
    }
}
