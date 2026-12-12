<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * Answers whether a program would run, without running it.
 *
 * It is separate from {@see ToolPathResolver}, which reads configuration alone. This class
 * touches the filesystem, and the two questions fail differently: a resolver returning
 * `ffmpeg` is correct on a box with no ffmpeg installed, and only this class says the
 * command will fail.
 *
 * Without it, the first sign of a mistyped `tools.ffmpeg_path` is a task failing hours later
 * with a shell error, and the second is the same error for every other task, because nothing
 * in the message says the binary is not where the user said it was.
 *
 * The PATH walk happens here rather than by shelling out to `where` or `command -v`. This
 * runs on every keystroke behind the settings field, and spawning a process per keystroke to
 * ask a question `is_file()` answers is a poor trade. It also keeps the answer right on
 * Windows, where `PATHEXT` supplies the extension and a subprocess would report on its own
 * environment.
 *
 * A configured path also has to pass {@see ToolPathTrust}, which reads the file's location and
 * never starts it. A refused path answers as nothing found, so every caller treats it the way it
 * treats a missing tool, and {@see self::refusal()} says why.
 */
final class ToolLocator
{
    /**
     * The filesystem mechanics: PATH walking, PATHEXT, the execute bit and canonicalization.
     *
     * It is constructed rather than injected, because it has no dependencies, no state and
     * no policy, and a third constructor parameter in front of the managed-tools port would
     * buy a substitutability nothing needs.
     */
    private readonly ExecutableSearch $search;

    /**
     * @param list<string> $wellKnownDirectories Absolute directories, where a `%VAR%`
     *        placeholder is allowed. It defaults to
     *        {@see ExecutableSearch::WINDOWS_WELL_KNOWN_DIRS}, the one declaration of that
     *        list, which `bin/install-tool.php`'s boot-free system probe also consults, so
     *        the installer and the running app cannot disagree about where a tool already
     *        is.
     *
     * The third parameter exists so a test can pass `[]`. Without it a test searches the real
     * `%ProgramFiles%`, and the premise that no tool is installed becomes true or false
     * depending on what the machine running it has. PHP-DI skips an optional parameter, so
     * production keeps the default list, which is the behavior wanted here. The managed-tools
     * port above is required for the opposite reason: skipping it would disable the probe
     * rather than fall back to a default.
     */
    public function __construct(
        private readonly ToolPathSettings $toolPaths,
        private readonly ManagedToolLocations $managedTools,
        private readonly array $wellKnownDirectories = ExecutableSearch::WINDOWS_WELL_KNOWN_DIRS,
    ) {
        $this->search = new ExecutableSearch();
    }

    /**
     * Where a tool will be executed from, or null when nothing will be.
     *
     * A configured path is checked as given, with no fallback. Falling back would show the
     * user a found tool while the app ran a different binary than the one they named.
     * Everything below applies when nothing is configured, which is the default. A path
     * {@see ToolPathTrust} refuses answers null here, whoever wrote it to config.json.
     *
     * The answer carries how the tool was found as well as where. Three of the four sources
     * are places the operating system will not look on its own, so a caller building a
     * command needs the source to know whether the bare name is a legal way to name the
     * tool. See {@see ToolSource}.
     */
    public function locate(ExternalTool $tool): ?ToolLocation
    {
        $configured = $this->toolPaths->configured($tool);
        if ($configured !== '') {
            $path = $this->locateProgram($configured);

            return $path === null || $this->refusal($tool, $configured) !== null
                ? null
                : new ToolLocation($path, ToolSource::Configured);
        }

        return $this->locateUnconfigured($tool);
    }

    /**
     * The state of the copies Tabularr installed, as each program's path, size and modification
     * time, so a cached answer of where the tools are can be keyed to it and found again as soon
     * as an antivirus empties or deletes one of them, or the copy is installed again.
     */
    public function managedState(): string
    {
        $state = [];
        foreach (ExternalTool::cases() as $tool) {
            $path = $this->managedTools->pathFor($tool);
            if ($path === null) {
                continue;
            }
            clearstatcache(true, $path);
            $state[] = $path . ':' . (is_file($path) ? (int) @filesize($path) . ':' . (int) @filemtime($path) : 'none');
        }

        return sha1(implode("\n", $state));
    }

    /**
     * Whether a program found earlier is still there to run, which a cached answer is checked
     * against. A copy Tabularr installed must also hold something, because an antivirus can
     * leave a file of 0 bytes where it removed the program.
     */
    public function isStillRunnable(ToolLocation $location): bool
    {
        clearstatcache(true, $location->path);

        return $this->search->isRunnable($location->path)
            && ($location->source !== ToolSource::Managed || self::holdsSomething($location->path));
    }

    /** Whether a file holds anything, which a program an antivirus emptied does not. */
    private static function holdsSomething(string $path): bool
    {
        clearstatcache(true, $path);

        return (int) @filesize($path) > 0;
    }

    /**
     * The same question for a path that has not been saved, which the settings page asks
     * while the user is typing.
     *
     * An empty value is not an error. It means the app finds the tool, and it gets the
     * search a blank setting gets at runtime, so the as-you-type verdict and the eventual
     * behavior cannot disagree.
     */
    public function locateCandidate(ExternalTool $tool, string $candidate): ?string
    {
        // The same normalization a saved value gets, which strips the quotes Explorer's
        // "Copy as path" adds, so the as-you-type verdict is about the value the runtime
        // would use.
        $candidate = ToolPathSettings::normalize($candidate);

        if ($candidate === '') {
            return $this->locateUnconfigured($tool)?->path;
        }

        return $this->refusal($tool, $candidate) === null ? $this->locateProgram($candidate) : null;
    }

    /**
     * The sentence refusing a path as this tool, or null when it may run or names no file.
     *
     * It reads the file's location and never starts it, so the settings page may ask per keystroke.
     */
    public function refusal(ExternalTool $tool, string $candidate): ?string
    {
        $candidate = ToolPathSettings::normalize($candidate);
        $located = $candidate === '' ? null : $this->locateProgram($candidate);
        if ($located === null) {
            return null;
        }

        return (new ToolPathTrust($this->toolPaths->trustedFolders(), ProgramFolders::accountWritesEverything()))
            ->refusal($tool, $candidate, $located);
    }

    /**
     * The GUI build found where the command-line tool was expected, or null.
     *
     * It is the diagnosis, asked once {@see locate()} or {@see locateCandidate()} has
     * returned null. {@see ExecutableSearch::isGuiProgram()} says what is rejected and why.
     * Without it the verdict for the most ordinary MediaInfo install on Windows is that it is
     * not installed, written to someone who can see MediaInfo in their Start menu. With it,
     * the message names the file and says which build is wanted.
     *
     * It takes the candidate the way {@see locateCandidate()} does, where `''` means the
     * search a blank setting gets, so one method serves the as-you-type verdict and the saved
     * state and the two cannot describe different files.
     *
     * The app's own managed tree is not searched. The installer places only the CLI zip's
     * contents there, so a GUI build in it would be a corrupt install rather than a user's
     * desktop app, and saying so is not this method's job.
     */
    public function locateGuiCandidate(ExternalTool $tool, string $candidate): ?string
    {
        $candidate = ToolPathSettings::normalize($candidate);
        if ($candidate !== '') {
            return $this->search->locateGui($candidate);
        }

        return $this->search->locateGui($tool->value)
            ?? $this->search->locateGuiInDirectories($tool->value, $this->wellKnownDirectories);
    }

    /**
     * The search performed when no path is configured, which runs managed, then `PATH`, then
     * the well-known directories.
     *
     * Managed comes first, and the order matters. A copy the app installed is the copy the
     * user asked for by pressing Install, and it wins over whatever is on `PATH`. Otherwise
     * pressing Install appears to do nothing on a machine that has a broken or old build
     * first in line, which is the machine most likely to press it.
     *
     * `PATH` stays ahead of the well-known directories, so an administrator who put a
     * specific build on `PATH` still gets it.
     */
    private function locateUnconfigured(ExternalTool $tool): ?ToolLocation
    {
        $managed = $this->managedTools->pathFor($tool);
        if ($managed !== null && $this->isRunnable($managed) && self::holdsSomething($managed)) {
            return new ToolLocation($this->canonical($managed), ToolSource::Managed);
        }

        $onPath = $this->locateProgram($tool->value);
        if ($onPath !== null) {
            return new ToolLocation($onPath, ToolSource::Path);
        }

        $wellKnown = $this->locateInWellKnownDirectories($tool);

        return $wellKnown === null ? null : new ToolLocation($wellKnown, ToolSource::WellKnown);
    }

    /** The standard Windows install locations that never reach `PATH`. */
    private function locateInWellKnownDirectories(ExternalTool $tool): ?string
    {
        return $this->search->locateInDirectories($tool->value, $this->wellKnownDirectories);
    }

    private function locateProgram(string $program): ?string
    {
        return $this->search->locate($program);
    }

    private function isRunnable(string $path): bool
    {
        return $this->search->isRunnable($path);
    }

    private function canonical(string $path): string
    {
        return $this->search->canonical($path);
    }
}
