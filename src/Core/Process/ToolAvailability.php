<?php

declare(strict_types=1);

namespace App\Core\Process;

use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Utils\NameMark;
use App\Core\Utils\SettingsPath;

/**
 * Whether this machine can run a tool, answered cheaply enough to ask before every command.
 *
 * {@see ToolLocator} answers the same question for the settings page, one keystroke at a
 * time. Nothing on the execution path asked it, so a missing binary was discovered by
 * spawning it: the shell answered 127, and {@see \App\Core\Process\CommandRunner} reported
 * `Command failed with return code: 127`, which names neither the tool nor the fix, on a
 * task the user started hours earlier. This class makes checking first affordable.
 *
 * Every tool is probed in one pass and stored under
 * {@see CacheNamespace::CONFIG_GLOBAL}. That is the correct namespace rather than a
 * convenient one: `tools.*_path` keys are `store => file`, so the only setting that can change
 * a verdict is in config.json, and
 * {@see \App\Config\Writing\ConfigJsonStore} bumps this namespace on every successful
 * mutate. A tool path saved in one FrankenPHP worker makes every worker re-probe on its next
 * request. The disk changes a verdict too, so the key of the stored answer carries the state of
 * the copies Tabularr installed and of the folders the tools are searched in.
 *
 * The six are probed together rather than lazily per tool. The health list wants the whole
 * set, a per-tool key would multiply cache entries by six for no gain, and the expensive
 * case, an absent tool that walks all of `PATH`, is the one a lazy cache would leave for the
 * next caller to repeat.
 *
 * A found program is then asked for its version once per tool and cache generation, through
 * {@see ToolIdentityCheck}, whose answer {@see SharedToolIdentityCheck} keeps for every process of
 * the app, so a newly started worker reads the pass another one stored rather than running the
 * program again. A program that runs and is not the tool, such as a wrong file at
 * the FFmpeg path, counts as unavailable with that reason, so every task that needs the tool
 * is refused the same way. Each tool is asked only when something needs it, so a process
 * that uses FFmpeg alone spawns one version check.
 */
final class ToolAvailability
{
    /**
     * Where every missing-tool message sends the reader, in one wording and one place. Its path
     * is `SettingsPath::Tools->then('Custom Executable Paths')` written as a constant and marked
     * as a name, which `SettingsPathTest` checks.
     */
    public const string FIX_HINT = 'Set its location under ' . NameMark::OPEN . SettingsPath::Tools->value . SettingsPath::LATER_ARROW
        . "Custom\u{00A0}Executable\u{00A0}Paths" . NameMark::CLOSE . '.';

    /** The diagnosis of a tool that nothing was found for and no path is set for, with the tool's label for `%s`. */
    public const string NOT_INSTALLED = '%s is not installed, or not on this machine\'s PATH.';

    public function __construct(
        private readonly ToolLocator      $toolLocator,
        private readonly ToolPathSettings $toolPaths,
        private readonly VersionedCache   $cache,
        private readonly ToolIdentityCheck $identity,
    ) {}

    public function isAvailable(ExternalTool $tool): bool
    {
        return $this->location($tool) !== null;
    }

    /** Where the tool will run from, or null when it will not run. */
    public function locate(ExternalTool $tool): ?string
    {
        return $this->location($tool)?->path;
    }

    /**
     * The same answer with the source attached, which is what {@see ToolPathResolver} builds
     * a command's program from, because only the source says whether the bare name is a legal
     * way to name the tool. See {@see ToolSource}.
     */
    public function location(ExternalTool $tool): ?ToolLocation
    {
        $found = $this->found($tool);

        return $found !== null && $this->identityMismatch($tool, $found) === null ? $found : null;
    }

    /**
     * The GUI build found where this tool should be, or null. It is the reason a tool that is
     * installed still cannot run. See {@see ToolLocator::locateGuiCandidate()}.
     *
     * It is answered out of the same cached probe as everything else rather than by searching
     * on demand. `unavailableReason()` below is on the per-file failure path: with mediainfo
     * missing, the single-file mediainfo path asks for one message per
     * pending file, so a `PATH` walk here would be a full walk per file, thousands of them,
     * on the box that is already broken.
     */
    public function guiFoundInstead(ExternalTool $tool): ?string
    {
        return $this->probe()[$tool->value]['gui'] ?? null;
    }

    /**
     * Why the tool cannot run, as one sentence. It is the shared diagnosis.
     *
     * The two faults need opposite fixes and never collapse into one not-found. A tool that
     * was never configured wants an install or a path, and a configured one that is missing
     * is a mistake in a value the user is looking at, which is why the configured branch
     * quotes the path back.
     *
     * A caller adds its own context: the health list appends what the tool is for, and a
     * command failure appends {@see self::FIX_HINT}. Neither restates the diagnosis.
     */
    public function unavailableReason(ExternalTool $tool): string
    {
        return $this->faultReason($tool) ?? sprintf(self::NOT_INSTALLED, $tool->label());
    }

    /** Whether the tool cannot run because nothing was found and no path is configured, so an install fixes it. */
    public function isNotInstalled(ExternalTool $tool): bool
    {
        return !$this->isAvailable($tool) && $this->faultReason($tool) === null;
    }

    /**
     * The program of this tool that is there and empty, or null. It is the program found
     * earlier, wherever it was found, when its file is now empty, or the copy Tabularr installed
     * that the search passed by because it is empty. An antivirus leaves a file of 0 bytes where
     * it removed a program, and such a file is there, so it is never called missing.
     */
    public function emptyProgram(ExternalTool $tool): ?string
    {
        $entry = $this->probe()[$tool->value] ?? null;
        $location = $entry['location'] ?? null;
        if ($location !== null) {
            $stamp = $this->toolLocator->fileStamp($location->path);

            return $stamp !== null && $stamp['size'] === 0 ? $location->path : null;
        }

        return $entry['empty'] ?? null;
    }

    /**
     * The sentence that names a program of this tool that is there and empty, which Status and
     * the Media Tools page both show, so the two say the same of one file.
     */
    public static function emptyProgramSentence(ExternalTool $tool, string $path): string
    {
        return sprintf('The %s program at %s is an empty file, so it cannot run.', $tool->label(), $path);
    }

    /**
     * The sentence that names the programs of one package that are there and empty, in the
     * singular for one program, so a single emptied MediaInfo is not called "these programs".
     *
     * @param non-empty-list<string> $labels
     */
    public static function emptyProgramsSentence(array $labels): string
    {
        return count($labels) === 1
            ? sprintf('This program is an empty file, so it cannot run: %s.', $labels[0])
            : sprintf('These programs are empty files, so they cannot run: %s.', implode(', ', $labels));
    }

    /**
     * Whether the tool cannot run because the copy Tabularr installed is there and empty, so
     * installing it again fixes it.
     */
    public function isEmptiedInstalledCopy(ExternalTool $tool): bool
    {
        return !$this->isAvailable($tool) && ($this->probe()[$tool->value]['empty'] ?? null) !== null;
    }

    /** Why a tool that is there, or that a path is configured for, cannot run. Null when it is not installed. */
    private function faultReason(ExternalTool $tool): ?string
    {
        $configured = $this->toolPaths->configured($tool);
        $refused = $this->probe()[$tool->value]['refused'] ?? null;
        if ($refused !== null && $configured !== '') {
            return $refused;
        }

        // Ahead of both branches below, because it is the one fault whose fix neither
        // describes. The file is where it should be and the user installed it deliberately,
        // so neither a missing install nor an empty path is true, and a reader who trusted
        // either would go looking for a problem that is not there.
        $gui = $this->guiFoundInstead($tool);
        if ($gui !== null) {
            return sprintf(
                '%s at %s is the desktop application, not the command-line build Tabularr runs'
                . '. It opens a window instead of writing its output.',
                $tool->label(),
                $gui,
            );
        }

        $empty = $this->emptyProgram($tool);
        if ($empty !== null) {
            return self::emptyProgramSentence($tool, $empty);
        }

        $found = $this->found($tool);
        $mismatch = $found === null ? null : $this->identityMismatch($tool, $found);
        if ($mismatch !== null) {
            return $mismatch;
        }

        return $configured === '' ? null : sprintf(
            'No executable exists at the path configured for %s (%s).',
            $tool->label(),
            $configured,
        );
    }

    /**
     * The full message for a command that could not be attempted, which is the diagnosis plus
     * the fix.
     *
     * It replaces `Command failed with return code: 127` at the one place every tool
     * invocation passes through.
     */
    public function unavailableMessage(ExternalTool $tool): string
    {
        return $this->unavailableReason($tool) . ' ' . self::FIX_HINT;
    }

    /**
     * Where the probe found the tool, before anything asked whether it is the tool. A program
     * found earlier that is gone or empty now is found nowhere, because the cached answer
     * outlives the file, and a person must not read that a tool is ready when it cannot run.
     */
    private function found(ExternalTool $tool): ?ToolLocation
    {
        $location = $this->probe()[$tool->value]['location'] ?? null;

        return $location !== null && $this->toolLocator->isStillRunnable($location) ? $location : null;
    }

    /**
     * Why the found program is not the tool, or null when it is, asked once per tool, program
     * and cache generation. The program's path, size and modification time are part of the key,
     * so a verdict never outlives the file it was about, and a program emptied or replaced
     * where it was found is asked again.
     */
    private function identityMismatch(ExternalTool $tool, ToolLocation $found): ?string
    {
        $stamp = $this->toolLocator->fileStamp($found->path);
        $stored = $this->cache->get(
            CacheNamespace::CONFIG_GLOBAL,
            'external_tool_identity.' . $tool->value . '.' . sha1($found->path . '|' . ($stamp === null ? 'none' : $stamp['size'] . '|' . $stamp['modified'])),
            fn(): array => ['mismatch' => $this->identity->mismatch($tool, $found->path)],
        );
        $mismatch = is_array($stored) ? ($stored['mismatch'] ?? null) : null;

        return is_string($mismatch) ? $mismatch : null;
    }

    /**
     * Every tool's resolved location, plus the refused GUI build for the ones that resolved
     * to nothing, probed once per cache generation.
     *
     * The entries are stored as plain arrays because the cache is a serialized store, and
     * rebuilt through {@see ToolLocation::fromArray()}, which discards an entry it cannot
     * read rather than trusting the shape. An entry written by an older build is one PATH
     * walk to replace and a fatal to keep. The cache key carries `.diagnosed` because it
     * answers a different question than an earlier key did, so a stale entry of the old shape
     * misses rather than half-matching, and a location found before the trust rule never answers.
     *
     * The GUI search runs only where the location is null. On a healthy box that is never, so
     * the second walk costs nothing, and on a broken one it runs once per cache generation
     * rather than once per failing command.
     *
     * The copy Tabularr installed that the search passed by because it is empty is kept as well,
     * so the reason the tool cannot run can say so. The key changes when that copy does.
     *
     * @return array<string, array{location: ToolLocation|null, gui: string|null, refused: string|null, empty: string|null}>
     */
    private function probe(): array
    {
        // The key carries the state of the copies Tabularr installed, so a copy an antivirus
        // emptied or deleted, or one installed again, is probed again at once rather than at
        // the next settings write. It carries the times of the searched folders as well, so a tool
        // the system's package manager installs is found without a restart.
        $key = 'external_tool_locations.trust.' . $this->toolLocator->managedState() . '.' . $this->toolLocator->searchedFoldersState();
        /** @var array<string, mixed> $stored */
        $stored = $this->cache->get(CacheNamespace::CONFIG_GLOBAL, $key, fn(): array => $this->toolLocator->inOnePass(function (): array {
            $probed = [];
            foreach (ExternalTool::cases() as $tool) {
                $location = $this->toolLocator->locate($tool);
                $probed[$tool->value] = [
                    'refused'  => $location === null ? $this->toolLocator->refusal($tool, $this->toolPaths->configured($tool)) : null,
                    'location' => $location?->toArray(),
                    'gui'      => $location !== null
                        ? null
                        : $this->toolLocator->locateGuiCandidate($tool, $this->toolPaths->configured($tool)),
                    'empty'    => $location === null ? $this->toolLocator->emptiedManagedCopy($tool) : null,
                ];
            }

            return $probed;
        }));

        $probed = [];
        foreach ($stored as $name => $entry) {
            $gui = is_array($entry) ? ($entry['gui'] ?? null) : null;
            $refused = is_array($entry) ? ($entry['refused'] ?? null) : null;
            $empty = is_array($entry) ? ($entry['empty'] ?? null) : null;
            $probed[$name] = [
                'location' => ToolLocation::fromArray(is_array($entry) ? ($entry['location'] ?? null) : null),
                'gui'      => is_string($gui) ? $gui : null,
                'refused'  => is_string($refused) ? $refused : null,
                'empty'    => is_string($empty) ? $empty : null,
            ];
        }

        return $probed;
    }
}
