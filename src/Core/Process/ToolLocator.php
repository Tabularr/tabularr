<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Config\SettingsRegistry;
use App\Core\Utils\MonotonicClock;
use App\Core\Utils\SystemMonotonicClock;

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
     * What {@see managedState()} last read, and when, which answers again until
     * {@see SettingsRegistry::TOOL_FILES_CHECK_SECONDS} have passed.
     *
     * @var array{state: string, at: float}|null
     */
    private ?array $managedStateRead = null;

    /**
     * What {@see searchedFoldersState()} last read, and until when it answers.
     *
     * @var array{times: string, state: string, until: float}|null
     */
    private ?array $foldersStateRead = null;

    /**
     * What {@see isStillRunnable()} read of each program, and when, under the same rule.
     *
     * @var array<string, array{runnable: bool, at: float}>
     */
    private array $runnableReads = [];

    /**
     * What {@see fileStamp()} read of each program, and when, under the same rule.
     *
     * @var array<string, array{stamp: array{size: int, modified: int}|null, at: float}>
     */
    private array $stampReads = [];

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
     * rather than fall back to a default. The clock is optional for the same reason as the list,
     * so a test can move it past the time a read of the programs' files stands.
     */
    public function __construct(
        private readonly ToolPathSettings $toolPaths,
        private readonly ManagedToolLocations $managedTools,
        private readonly array $wellKnownDirectories = ExecutableSearch::WINDOWS_WELL_KNOWN_DIRS,
        private readonly MonotonicClock $clock = new SystemMonotonicClock(),
    ) {
        $this->search = new ExecutableSearch();
    }

    /**
     * Runs questions about several tools as one search, as {@see ExecutableSearch::inOnePass()} says.
     *
     * @template T
     * @param callable(): T $questions
     * @return T
     */
    public function inOnePass(callable $questions): mixed
    {
        return $this->search->inOnePass($questions);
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
     *
     * A read stands for {@see SettingsRegistry::TOOL_FILES_CHECK_SECONDS}, because every
     * question about a tool asks for it, and a page asks dozens.
     */
    public function managedState(): string
    {
        $now = $this->clock->now();
        if ($this->managedStateRead !== null && $now - $this->managedStateRead['at'] < SettingsRegistry::TOOL_FILES_CHECK_SECONDS) {
            return $this->managedStateRead['state'];
        }

        $state = $this->readManagedState();
        $this->managedStateRead = ['state' => $state, 'at' => $now];

        return $state;
    }

    private function readManagedState(): string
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
     * The modification times of every folder a tool is searched for in, so a cached answer of where
     * the tools are can be keyed to it. A program added to a folder changes the folder's time, so
     * a tool the system's package manager installs is found without a restart.
     *
     * A folder's time is in whole seconds, so a program added within the second the folder was read
     * in leaves the same time. The read after a changed one therefore answers a state of its own,
     * and a caller searches once more when that second is over.
     *
     * A read stands for {@see SettingsRegistry::TOOL_FOLDERS_CHECK_SECONDS}, and longer where the
     * folders answer slowly.
     */
    public function searchedFoldersState(): string
    {
        $now = $this->clock->now();
        if ($this->foldersStateRead !== null && $now < $this->foldersStateRead['until']) {
            return $this->foldersStateRead['state'];
        }

        $times = $this->readSearchedFolderTimes();
        $state = $times . ($times === ($this->foldersStateRead['times'] ?? null) ? ':settled' : ':changed');
        $read = $this->clock->now();
        $this->foldersStateRead = ['times' => $times, 'state' => $state, 'until' => $read + max(
            SettingsRegistry::TOOL_FOLDERS_CHECK_SECONDS,
            ($read - $now) * SettingsRegistry::TOOL_FOLDERS_READ_SHARE,
        )];

        return $state;
    }

    private function readSearchedFolderTimes(): string
    {
        $folders = $this->search->searchedFolders($this->wellKnownDirectories);
        foreach (ExternalTool::cases() as $tool) {
            $configured = $this->toolPaths->configured($tool);
            if (dirname($configured) !== '.' && $configured !== '') {
                $folders[] = dirname($configured);
            }
        }

        $times = [];
        foreach (array_unique($folders) as $folder) {
            clearstatcache(true, $folder);
            $times[] = $folder . ':' . (int) @filemtime($folder);
        }

        return sha1(implode("\n", $times));
    }

    /**
     * Whether a program found earlier is still there to run, which a cached answer is checked
     * against. A copy Tabularr installed must also hold something, because an antivirus can
     * leave a file of 0 bytes where it removed the program. A read stands for
     * {@see SettingsRegistry::TOOL_FILES_CHECK_SECONDS}, as {@see managedState()}'s does.
     */
    public function isStillRunnable(ToolLocation $location): bool
    {
        $now = $this->clock->now();
        $key = $location->source->value . ':' . $location->path;
        $read = $this->runnableReads[$key] ?? null;
        if ($read !== null && $now - $read['at'] < SettingsRegistry::TOOL_FILES_CHECK_SECONDS) {
            return $read['runnable'];
        }

        // Only the reads that still stand are kept, so a worker that lives for months holds
        // one entry per program it asked about in the last moment and no more.
        $this->runnableReads = array_filter(
            $this->runnableReads,
            static fn(array $kept): bool => $now - $kept['at'] < SettingsRegistry::TOOL_FILES_CHECK_SECONDS,
        );
        $runnable = $this->readStillRunnable($location);
        $this->runnableReads[$key] = ['runnable' => $runnable, 'at' => $now];

        return $runnable;
    }

    private function readStillRunnable(ToolLocation $location): bool
    {
        clearstatcache(true, $location->path);

        return $this->search->isRunnable($location->path)
            && ($location->source !== ToolSource::Managed || self::holdsSomething($location->path));
    }

    /**
     * A program's size and modification time, or null when there is no file to read, which an
     * answer about the program is stored under, so the answer is asked again once the program
     * changes, as when an antivirus empties it. A read stands for
     * {@see SettingsRegistry::TOOL_FILES_CHECK_SECONDS}, as {@see managedState()}'s does.
     *
     * @return array{size: int, modified: int}|null
     */
    public function fileStamp(string $path): ?array
    {
        $now = $this->clock->now();
        $read = $this->stampReads[$path] ?? null;
        if ($read !== null && $now - $read['at'] < SettingsRegistry::TOOL_FILES_CHECK_SECONDS) {
            return $read['stamp'];
        }

        $this->stampReads = array_filter(
            $this->stampReads,
            static fn(array $kept): bool => $now - $kept['at'] < SettingsRegistry::TOOL_FILES_CHECK_SECONDS,
        );
        clearstatcache(true, $path);
        $size = is_file($path) ? @filesize($path) : false;
        $modified = $size === false ? false : @filemtime($path);
        $stamp = $size === false || $modified === false ? null : ['size' => $size, 'modified' => $modified];
        $this->stampReads[$path] = ['stamp' => $stamp, 'at' => $now];

        return $stamp;
    }

    /**
     * The program of the copy Tabularr installed of this tool when it is there and empty, or
     * null. The search passes such a copy by, so this is how the reason the tool cannot run says
     * that its program is an empty file rather than that nothing was found. A tool with a typed
     * path is never looked for there, so it has none.
     */
    public function emptiedManagedCopy(ExternalTool $tool): ?string
    {
        if ($this->toolPaths->configured($tool) !== '') {
            return null;
        }
        $managed = $this->managedTools->pathFor($tool);

        return $managed !== null && is_file($managed) && !self::holdsSomething($managed) ? $managed : null;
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
