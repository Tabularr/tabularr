<?php

declare(strict_types=1);

namespace App\Streaming;

use App\Config\SettingsRegistry;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;

/**
 * Feature-detects optional ffmpeg options that vary by installed version.
 *
 * Passing an option the local ffmpeg does not know makes it exit immediately, so
 * anything version-gated is probed rather than assumed. The probe is an injected
 * input rather than a static call, so the command builder is a pure function of its
 * arguments and a test can pin either answer without a matching ffmpeg on the box.
 *
 * Memoized per instance, not per process. The answer describes the installed binary,
 * so it cannot change under a running process, and run state must never be latched
 * onto an object that FrankenPHP workers keep between requests. Instance scope also
 * keeps the probe from leaking across tests.
 */
class FfmpegCapabilities
{
    private ?bool $readrateBurstSupported = null;

    public function __construct(
        private readonly ToolPathResolver $toolPaths,
        private readonly CommandRunner $commands,
    ) {}

    /**
     * Whether the installed ffmpeg knows -readrate_initial_burst, added in ffmpeg 6.1.
     * Probed once per instance through the long option listing.
     *
     * The memo describes the binary `tools.ffmpeg_path` points at, so pointing that key
     * somewhere else needs a restart to be re-probed. That is the contract of every
     * other `store => file` key.
     *
     * @phpstan-impure
     */
    public function supportsReadrateInitialBurst(): bool
    {
        if ($this->readrateBurstSupported === null) {
            $command = $this->toolPaths->commandLine(ExternalTool::Ffmpeg)
                ->with('-hide_banner', '-h', 'long');

            // The runner passes argv, so a configured `tools.ffmpeg_path` reaches
            // CreateProcess as one argument whatever it contains, and it reads stdout and
            // stderr while ffmpeg runs. Reading one to EOF before the other deadlocks once
            // the unread one fills its pipe. An ffmpeg that cannot be run, or that exits
            // non-zero, reads here as "does not support -readrate_initial_burst", which is
            // the answer that cannot break playback.
            $result = $this->commands->run($command, logDebug: false, timeoutSeconds: SettingsRegistry::KEYFRAME_PROBE_TIMEOUT_SECONDS);
            $out = $this->commands->output();
            $this->commands->clearOutput();

            $this->readrateBurstSupported = $result->isSuccess() && str_contains($out, 'readrate_initial_burst');
        }
        return $this->readrateBurstSupported;
    }
}
