<?php

declare(strict_types=1);

namespace App\MediaProcessing\Pipeline\Processors;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRedactor;
use App\Core\Process\CommandRunner;
use App\Core\Process\ExternalTool;
use App\Core\Process\ToolPathResolver;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Pipeline\Services\FileInstaller;
use App\MediaProcessing\Pipeline\Services\HardLinkGuard;
use App\MediaProcessing\Pipeline\Services\MatroskaHeaderKeeper;
use App\Streaming\MatroskaSegment;

/**
 * Edits the header of an MKV where it stands with mkvpropedit, which copies nothing.
 *
 * Every command runs inside {@see MatroskaHeaderKeeper::edit()}, so an edit that fails or is stopped
 * leaves the file as it was, and so do several commands of which a later one fails. A failed edit is
 * a failure under `--ignore-errors` too, because the file then holds none of the edit.
 */
class MkvPropEditProcessor
{
    private readonly CommandRunner $execCommand;


    private bool $isDryRun = false;
    private bool $finalize = true;
    /**
     * Per-track mkvpropedit arguments, keyed by track key (see {@see trackKey()}) then by property name
     * (title/language/default/force/enabled/hearing/visual/commentary/original) so
     * setting the same property twice replaces rather than duplicates it.
     *
     * Each entry is an argv fragment, such as `['--set', 'name=Director\'s Cut']`, and not
     * a pre-escaped string. A track name is copied out of the source file's metadata and is
     * as arbitrary as a filename: it has carried `$(…)`, and it can carry `%`, `!` and
     * quotes. As argv elements none of those are syntax to anyone.
     *
     * @var array<string, array<string, list<string>>>
     */
    private array $trackArguments = [];

    /**
     * The segment-info arguments (currently only `title`), keyed by property name for
     * the same reason as {@see $trackArguments}. Held apart from them because
     * mkvpropedit addresses it with `--edit info`, not `--edit track:=<uid>`.
     *
     * @var array<string, list<string>>
     */
    private array $containerArguments = [];

    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly FileInstaller   $fileInstaller,
        CommandRunner     $execCommand,
        private readonly ResultHandler   $resultHandler,
        private readonly ToolPathResolver $toolPaths,
        private readonly HardLinkGuard   $hardLinkGuard,
        private readonly MatroskaHeaderKeeper $headerKeeper,
    ) {
        $this->execCommand = $execCommand;
    }

    // Public setters for existing properties.
    public function setIsDryRun(bool $isDryRun): void
    {
        $this->isDryRun = $isDryRun;
    }

    public function setFinalize(bool $finalize): void
    {
        $this->finalize = $finalize;
    }

    public function isDryRun(): bool
    {
        return $this->isDryRun;
    }

    public function isFinalize(): bool
    {
        return $this->finalize;
    }

    /**
     * The container's own segment-info title, which MediaInfo calls the General title.
     *
     * An empty string deletes the property rather than setting it blank, which is what
     * mkvpropedit's `--delete` is for: a cleaned title that reduces to nothing means the
     * file should have no title, not a title of "".
     */
    public function setContainerTitle(string $title): self
    {
        $this->containerArguments['title'] = $title === ''
            ? ['--delete', 'title']
            : ['--set', 'title=' . $title];
        return $this;
    }

    // Track property setters.
    public function setTrackTitle(string $trackKey, string $title): self
    {
        $this->trackArguments[$trackKey]['title'] = ['--set', 'name=' . $title];
        return $this;
    }

    /** Removes the track's name, for a track that had none. */
    public function deleteTrackTitle(string $trackKey): self
    {
        $this->trackArguments[$trackKey]['title'] = ['--delete', 'name'];
        return $this;
    }

    public function setTrackLanguage(string $trackKey, string $language): self
    {
        $this->trackArguments[$trackKey]['language'] = ['--set', 'language=' . $language];
        return $this;
    }

    /**
     * Sets the BCP-47 language-ietf element, such as "en-US", which the legacy `language`
     * element cannot represent, since it stores only an ISO-639-2 code. Pair it with
     * {@see setTrackLanguage()} for the base code, so players that do not read IETF tags
     * still resolve the language.
     */
    public function setTrackLanguageIetf(string $trackKey, string $languageIetf): self
    {
        $this->trackArguments[$trackKey]['language_ietf'] = ['--set', 'language-ietf=' . $languageIetf];
        return $this;
    }

    /** Removes the track's BCP-47 language element, for a track that had none. */
    public function deleteTrackLanguageIetf(string $trackKey): self
    {
        $this->trackArguments[$trackKey]['language_ietf'] = ['--delete', 'language-ietf'];
        return $this;
    }

    public function setTrackDefault(string $trackKey, bool $default): self
    {
        $this->trackArguments[$trackKey]['default'] = ['--set', 'flag-default=' . ($default ? '1' : '0')];
        return $this;
    }

    public function setTrackForced(string $trackKey, bool $forced): self
    {
        $this->trackArguments[$trackKey]['force'] = ['--set', 'flag-forced=' . ($forced ? '1' : '0')];
        return $this;
    }

    public function setTrackEnabled(string $trackKey, bool $enabled): self
    {
        $this->trackArguments[$trackKey]['enabled'] = ['--set', 'flag-enabled=' . ($enabled ? '1' : '0')];
        return $this;
    }

    public function setTrackHearingImpaired(string $trackKey, bool $hearingImpaired): self
    {
        $this->trackArguments[$trackKey]['hearing'] = ['--set', 'flag-hearing-impaired=' . ($hearingImpaired ? '1' : '0')];
        return $this;
    }

    public function setTrackVisualImpaired(string $trackKey, bool $visualImpaired): self
    {
        $this->trackArguments[$trackKey]['visual'] = ['--set', 'flag-visual-impaired=' . ($visualImpaired ? '1' : '0')];
        return $this;
    }

    public function setTrackCommentary(string $trackKey, bool $commentary): self
    {
        $this->trackArguments[$trackKey]['commentary'] = ['--set', 'flag-commentary=' . ($commentary ? '1' : '0')];
        return $this;
    }

    public function setTrackOriginal(string $trackKey, bool $original): self
    {
        $this->trackArguments[$trackKey]['original'] = ['--set', 'flag-original=' . ($original ? '1' : '0')];
        return $this;
    }

    /**
     * The key the setters take for a track, which is its UID, or `#N` for the Nth track of the file,
     * counted from 1 in the order the file lists its tracks, when the track has no UID. Most files
     * give every track a UID, but files written by old or unusual muxers may not, and mkvpropedit
     * can still edit such a track in place when it is named by its position. A UID is a number, so
     * the two forms never collide.
     */
    public static function trackKey(?string $uid, int $position): string
    {
        return $uid !== null && $uid !== '' ? $uid : '#' . $position;
    }

    /** The mkvpropedit selector of a track key: `track:=<uid>`, or `track:N` for the Nth track. */
    private static function selector(string $trackKey): string
    {
        return str_starts_with($trackKey, '#') ? 'track:' . substr($trackKey, 1) : 'track:=' . $trackKey;
    }

    /**
     * The mkvpropedit commands that apply the queued edits to the file at `$path`, in order.
     *
     * One command carries every edit while each edited track has a UID. mkvpropedit tells the
     * tracks of one command apart by their UIDs, so it applies the edits of two tracks without one
     * to the same track, and while any edited track has none, each track's edits run in a command
     * of their own, the segment's title in the first. mkvpropedit gives every track of the file a
     * UID when it edits one, and a track's number stays its position in the file, so the later
     * commands still reach the tracks their keys name.
     *
     * @return list<CommandLine>
     */
    private function commands(string $path): array
    {
        $bare = $this->toolPaths->commandLine(ExternalTool::MkvPropEdit)->with($path);
        $command = $bare;
        // Segment info first: `--edit info` applies to everything up to the next --edit.
        if ($this->containerArguments !== []) {
            $command = $command->with('--edit', 'info');
            foreach ($this->containerArguments as $arg) {
                $command = $command->withAll($arg);
            }
        }
        // A UID that is a number is an integer key of the array, so each key is read as a string.
        $oneEach = array_filter(array_keys($this->trackArguments), static fn(int|string $key): bool => str_starts_with((string) $key, '#')) !== [];
        $commands = [];
        $edits = 0;
        foreach ($this->trackArguments as $trackKey => $properties) {
            if ($oneEach && $edits > 0) {
                $commands[] = $command;
                $command = $bare;
            }
            $command = $command->with('--edit', self::selector((string) $trackKey));
            foreach ($properties as $arg) {
                $command = $command->withAll($arg);
            }
            $edits++;
        }
        $commands[] = $command;

        return $commands;
    }

    public function clearTrackArguments(): void
    {
        $this->trackArguments = [];
        $this->containerArguments = [];
    }

    /** @return Result<null> */

    public function applyTrackProperties(TaskRunFile $taskRunFile): Result
    {
        if (empty($this->trackArguments) && empty($this->containerArguments)) {
            return Result::noOp('No track properties to apply.', LogLevel::Debug);
        }

        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            $this->clearTrackArguments();
            return $planned;
        }

        $linked = $this->hardLinkGuard->beforeInPlaceEdit($taskRunFile, $this->isDryRun)->log($this->resultHandler, __METHOD__);
        if ($linked->isFailureOrNoOp()) {
            $this->clearTrackArguments();
            return $linked;
        }

        if ($this->isDryRun) {
            return Result::dryRunNoOp('Dry run: would apply track properties.');
        }

        $this->logger->verbose('Applying track properties...');

        $commands = $this->commands($taskRunFile->getRealPath());
        $writes = [...($this->containerArguments === [] ? [] : [MatroskaSegment::ID_INFO]), ...($this->trackArguments === [] ? [] : [MatroskaSegment::ID_TRACKS])];

        // The arguments have been spent on this file, so they are cleared before the commands
        // run, on every exit rather than one of them. This object is a container singleton, so
        // a path that returns before the clear leaves one file's edits standing for the next
        // one. A failed mkvpropedit and `finalize=false`, the shape both TrackEdit tasks use,
        // are two such paths.
        $this->clearTrackArguments();

        $edited = $this->runOn($taskRunFile->getRealPath(), $commands, $writes, 'Applying track properties failed: ');
        if ($edited->isFailure()) {
            return $edited;
        }

        if (!$this->finalize) {
            return Result::success();
        }

        $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);

        if ($finalizeResult->isFailure()) {
            return $finalizeResult;
        }

        return Result::success('Track properties applied.');
    }

    /**
     * Runs the commands on the file one after another until one fails.
     *
     * @param list<CommandLine> $commands
     * @param list<int> $writes The IDs of the parts of the file they write.
     * @return Result<null>
     */
    private function runOn(string $path, array $commands, array $writes, string $failed): Result
    {
        return $this->headerKeeper->edit($path, function () use ($commands, $failed): Result {
            foreach ($commands as $command) {
                $this->logger->verbose('Command: ' . CommandRedactor::redact($command->render()));
                $ran = $this->execCommand->run($command)->log($this->resultHandler, __METHOD__);
                if ($ran->isFailureOrNoOp()) {
                    return Result::commandFailure($failed . $ran->getMessage())->withCause($ran);
                }
            }

            return Result::success('', LogLevel::Debug);
        }, $writes);
    }

    /** @return Result<null> */

    public function addTrackStatistics(TaskRunFile $taskRunFile): Result
    {
        $planned = $this->fileInstaller->planNewVersionPath($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($planned->isFailure()) {
            $this->clearTrackArguments();
            return $planned;
        }

        $linked = $this->hardLinkGuard->beforeInPlaceEdit($taskRunFile, $this->isDryRun)->log($this->resultHandler, __METHOD__);
        if ($linked->isFailureOrNoOp()) {
            $this->clearTrackArguments();
            return $linked;
        }

        $this->logger->verbose('Adding track statistics...');

        if ($this->isDryRun) {
            return Result::dryRunNoOp('Dry run: would add track statistics.');
        }

        $command = $this->toolPaths->commandLine(ExternalTool::MkvPropEdit)
            ->with('--add-track-statistics-tags', $taskRunFile->getRealPath());

        $edited = $this->runOn($taskRunFile->getRealPath(), [$command], [MatroskaSegment::ID_TAGS], 'Adding track statistics failed: ');
        if ($edited->isFailure()) {
            return $edited;
        }
        if ($this->finalize) {
            $finalizeResult = $this->finalize($taskRunFile)->log($this->resultHandler, __METHOD__);
            if ($finalizeResult->isFailure()) {
                return $finalizeResult;
            }
        }
        return Result::success('Track statistics added.');
    }

    /** @return Result<null> */

    public function finalize(TaskRunFile $taskRunFile): Result
    {
        // In-place metadata edit followed by a [CMvN] bump-rename. The install choke point
        // performs the rename, renames sidecars and records the transition on the item, so
        // the reconciler can follow the old file to the new one. Without that record a
        // rename breaks identity.
        $installResult = $this->fileInstaller->renameInPlace($taskRunFile)
            ->log($this->resultHandler, __METHOD__);
        if ($installResult->isFailure()) {
            return $installResult;
        }

        $this->logger->verbose('Track statistics added.');

        return Result::success();
    }
}
